<?php

namespace App\Employees;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentEpisode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Company-scoped employee links: the employee's current department and the
 * member account that represents the employee in self-service.
 */
class EmployeeLinkRegistry
{
    /**
     * Flag OFF: exactly the previous behaviour.
     * Flag ON: an employee with an Open employment records the change as an
     * effective-dated department fact (today, source legacy_department) through
     * EmploymentAssignmentRegistry, which also keeps employees.department_id as
     * the mirror. An employee with no employment and no facts keeps the previous
     * behaviour as a temporary M4-B reconciliation exception.
     */
    public function setDepartment(string $companyId, string $employeeId, ?string $departmentId): Employee
    {
        $routed = config('attendance.employment_assignments.enabled') === true;
        if ($routed) {
            $result = $this->setDepartmentThroughAssignments($companyId, $employeeId, $departmentId);
            if ($result instanceof Employee) {
                return $result;
            }
        }

        return DB::transaction(function () use ($companyId, $employeeId, $departmentId, $routed): Employee {
            $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->lockForUpdate()->first();
            if (! $employee instanceof Employee) {
                throw ValidationException::withMessages(['employee_id' => 'This employee does not belong to the active company.']);
            }
            // Re-check under the employee lock: the unlocked pre-read chose the legacy path.
            if ($routed && $this->assignmentState($companyId, $employeeId) !== 'legacy') {
                throw ValidationException::withMessages(['department_id' => 'This employee\'s employment changed while saving. Try again.']);
            }
            if ($departmentId !== null) {
                $department = Department::query()->where('company_id', $companyId)->where('id', $departmentId)->first();
                if (! $department instanceof Department || $department->status !== 'Active') {
                    throw ValidationException::withMessages(['department_id' => 'Choose an active department of the active company.']);
                }
            }
            $previous = $employee->department_id;
            if ($previous === $departmentId) {
                return $employee;
            }
            $employee->department_id = $departmentId;
            $employee->save();
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_EMPLOYEE, $employee->id, AuditEvent::ACTION_DEPARTMENT_ASSIGNED, ['department_id' => $previous], ['department_id' => $departmentId]);

            return $employee;
        });
    }

    /**
     * Flag ON only. Returns the employee when the change was handled through
     * employment assignments, or null when the legacy path applies.
     */
    private function setDepartmentThroughAssignments(string $companyId, string $employeeId, ?string $departmentId): ?Employee
    {
        $state = $this->assignmentState($companyId, $employeeId);
        if ($state === 'legacy') {
            return null;
        }
        if ($state === 'ended') {
            throw ValidationException::withMessages(['department_id' => 'Employment has ended; department history cannot be changed here.']);
        }
        if ($departmentId === null) {
            throw ValidationException::withMessages(['department_id' => 'A department cannot be removed from an active employment; change it instead.']);
        }
        $assignments = app(EmploymentAssignmentRegistry::class);
        $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->first();
        if ($employee instanceof Employee && $employee->department_id === $departmentId
            && $assignments->openReference($companyId, $employeeId, 'department') === $departmentId) {
            // Same as before: an unchanged department is a no-op.
            return $employee;
        }
        // The registry re-validates the Open employment, the department and the dates under its own locks.
        [$today] = $assignments->today($companyId);
        $assignments->record($companyId, $employeeId, $today, 'Legacy department assignment', ['department_id' => $departmentId], 'legacy_department');

        return Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();
    }

    /**
     * 'assignments' when the employee has an Open employment; 'ended' when it
     * has none but has recorded facts; 'legacy' when it has neither.
     */
    private function assignmentState(string $companyId, string $employeeId): string
    {
        $open = EmploymentEpisode::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('episode_status', 'Open')
            ->exists();
        if ($open) {
            return 'assignments';
        }

        return app(EmploymentAssignmentRegistry::class)->hasFacts($companyId, $employeeId) ? 'ended' : 'legacy';
    }

    public function linkMember(string $companyId, string $membershipId, ?string $employeeId): CompanyMembership
    {
        try {
            return DB::transaction(function () use ($companyId, $membershipId, $employeeId): CompanyMembership {
                $membership = CompanyMembership::query()->where('company_id', $companyId)->where('id', $membershipId)->lockForUpdate()->first();
                if (! $membership instanceof CompanyMembership) {
                    throw ValidationException::withMessages(['membership_id' => 'This member does not belong to the active company.']);
                }
                if ($employeeId !== null) {
                    $exists = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->exists();
                    if (! $exists) {
                        throw ValidationException::withMessages(['employee_id' => 'This employee does not belong to the active company.']);
                    }
                    $taken = CompanyMembership::query()
                        ->where('company_id', $companyId)
                        ->where('employee_id', $employeeId)
                        ->where('id', '!=', $membership->id)
                        ->exists();
                    if ($taken) {
                        throw ValidationException::withMessages(['employee_id' => 'Another member is already linked to this employee.']);
                    }
                }
                $previous = $membership->employee_id;
                if ($previous === $employeeId) {
                    return $membership;
                }
                $membership->employee_id = $employeeId;
                $membership->save();
                app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, $membership->id, AuditEvent::ACTION_MEMBER_EMPLOYEE_LINKED, ['employee_id' => $previous], ['employee_id' => $employeeId]);

                return $membership;
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505') {
                throw ValidationException::withMessages(['employee_id' => 'Another member is already linked to this employee.']);
            }

            throw $exception;
        }
    }
}
