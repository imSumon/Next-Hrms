<?php

namespace App\Organization;

use App\Employees\EmploymentAssignmentRegistry;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\LocationNode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Location node master (optional depth such as a factory unit) over the
 * approved `location_nodes` table. A node is created under one Active branch
 * of the active company; the branch cannot be changed afterwards (updates only
 * touch name and status).
 */
class LocationNodeRegistry extends MasterRecordRegistry
{
    public function __construct()
    {
        parent::__construct(LocationNode::class, AuditEvent::SUBJECT_LOCATION_NODE, AuditEvent::ACTION_LOCATION_NODE_CREATED);
    }

    protected function baseQuery(): Builder
    {
        return LocationNode::query()->with('branch');
    }

    protected function extraAttributes(string $companyId, array $attributes): array
    {
        $branchId = $attributes['branch_id'] ?? null;
        // Shared lock: the branch cannot be withdrawn while this node is being created under it.
        $branch = is_string($branchId)
            ? Branch::query()->where('company_id', $companyId)->where('id', $branchId)->sharedLock()->first()
            : null;
        if (! $branch instanceof Branch || $branch->status !== 'Active') {
            throw ValidationException::withMessages(['branch_id' => 'Choose an active branch of the active company.']);
        }

        return ['branch_id' => $branch->id];
    }

    /**
     * Lock order: parent branch FOR SHARE first (branch_id never changes, so it
     * is safe to read before locking), then the node FOR UPDATE, matching
     * BranchRegistry. Reactivation is checked against the freshly locked rows.
     */
    protected function guardStatusChange(Model $record, string $newStatus): void
    {
        $companyId = (string) $record->getAttribute('company_id');
        $branchStatus = Branch::query()
            ->where('company_id', $companyId)
            ->where('id', (string) $record->getAttribute('branch_id'))
            ->sharedLock()
            ->value('status');
        $current = LocationNode::query()->where('company_id', $companyId)->where('id', (string) $record->getAttribute('id'))->lockForUpdate()->value('status');
        if ($current === 'withdrawn' && $newStatus === 'Active' && $branchStatus !== 'Active') {
            throw ValidationException::withMessages(['status' => 'This unit\'s branch is withdrawn. Reactivate the branch first.']);
        }
        if ($current === 'Active' && $newStatus === 'withdrawn'
            && app(EmploymentAssignmentRegistry::class)->hasCurrentReference($companyId, 'location_node_id', (string) $record->getAttribute('id'))) {
            throw ValidationException::withMessages(['status' => 'Employees are currently assigned to this unit. Change their assignments first.']);
        }
    }
}
