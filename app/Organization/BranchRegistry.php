<?php

namespace App\Organization;

use App\Employees\EmploymentAssignmentRegistry;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\LocationNode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Lock order for branch and location-node lifecycle changes is always branch
 * row first, then node row. Withdrawal takes the branch FOR UPDATE; node
 * creation and node updates take it FOR SHARE, so the two never interleave.
 */
class BranchRegistry extends MasterRecordRegistry
{
    public function __construct()
    {
        parent::__construct(Branch::class, AuditEvent::SUBJECT_BRANCH, AuditEvent::ACTION_BRANCH_CREATED);
    }

    protected function guardStatusChange(Model $record, string $newStatus): void
    {
        $companyId = (string) $record->getAttribute('company_id');
        $branchId = (string) $record->getAttribute('id');
        $current = Branch::query()->where('company_id', $companyId)->where('id', $branchId)->lockForUpdate()->value('status');
        if ($current !== 'Active' || $newStatus !== 'withdrawn') {
            return;
        }

        $hasActiveUnits = LocationNode::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('status', 'Active')
            ->exists();
        if ($hasActiveUnits) {
            throw ValidationException::withMessages(['status' => 'This branch still has active units. Withdraw the active units first.']);
        }
        // Branch and location facts both carry branch_id.
        if (app(EmploymentAssignmentRegistry::class)->hasCurrentReference($companyId, 'branch_id', $branchId)) {
            throw ValidationException::withMessages(['status' => 'Employees are currently assigned to this branch. Change their assignments first.']);
        }
    }
}
