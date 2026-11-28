<?php

namespace App\Organization;

use App\Employees\EmploymentAssignmentRegistry;
use App\Models\AuditEvent;
use App\Models\Department;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class DepartmentRegistry extends MasterRecordRegistry
{
    public function __construct()
    {
        parent::__construct(Department::class, AuditEvent::SUBJECT_DEPARTMENT);
    }

    /**
     * Withdrawal is refused while a current or future employment assignment
     * references the department. Data-driven: with no assignment rows the
     * behaviour is exactly as before. The row lock serializes with assignment
     * writes, which hold the department FOR SHARE.
     */
    protected function guardStatusChange(Model $record, string $newStatus): void
    {
        $companyId = (string) $record->getAttribute('company_id');
        $id = (string) $record->getAttribute('id');
        $current = Department::query()->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->value('status');
        if ($current === 'Active' && $newStatus === 'withdrawn'
            && app(EmploymentAssignmentRegistry::class)->hasCurrentReference($companyId, 'department_id', $id)) {
            throw ValidationException::withMessages(['status' => 'Employees are currently assigned to this department. Change their assignments first.']);
        }
    }
}
