<?php

namespace App\Employees;

use App\Attendance\AttendancePayrollActionGrantCheck;
use App\Http\Middleware\RequireLeaveHrReader;
use App\Models\AttendancePayrollActionGrant;
use App\Models\CompanyMembership;
use App\Punch\PunchRecordingWriterGrant;

/**
 * UX-NAV-01B: who may read the company's employee directory and profiles.
 *
 * The directory (every employee's code and name) and other employees' profiles
 * are for members who manage employees or hold an existing operational grant
 * whose pages pick employees: an attendance or payroll action grant, the punch
 * recording writer grant, or an HR leave grant (leave-position writer, balance
 * confirmer, HR-assisted submitter). Any other active member is self-service and
 * may read only the employee record linked to their own membership. Every check
 * is scoped to the active company; no role names are used.
 */
class EmployeeDirectoryAccess
{
    public function __construct(
        private AttendancePayrollActionGrantCheck $actions,
        private PunchRecordingWriterGrant $punchWriter,
    ) {}

    public function allowsDirectory(string $userId, string $companyId): bool
    {
        $membership = $this->membership($userId, $companyId);
        if ($membership === null) {
            return false;
        }
        if ((bool) $membership->can_manage_employees) {
            return true;
        }
        foreach (AttendancePayrollActionGrant::ACTIONS as $action) {
            if ($this->actions->allows($userId, $companyId, $action)) {
                return true;
            }
        }

        return $this->punchWriter->allows($userId, $companyId)
            || RequireLeaveHrReader::allows($userId, $companyId);
    }

    public function allowsProfile(string $userId, string $companyId, string $employeeId): bool
    {
        $linked = $this->linkedEmployeeId($userId, $companyId);
        if ($linked !== null && hash_equals($linked, $employeeId)) {
            return true;
        }

        return $this->allowsDirectory($userId, $companyId);
    }

    public function linkedEmployeeId(string $userId, string $companyId): ?string
    {
        $employeeId = $this->membership($userId, $companyId)?->employee_id;

        return is_string($employeeId) && $employeeId !== '' ? $employeeId : null;
    }

    private function membership(string $userId, string $companyId): ?CompanyMembership
    {
        return CompanyMembership::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->first();
    }
}
