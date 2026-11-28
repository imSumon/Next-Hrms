<?php

namespace App\Leave;

use App\Models\LeaveApprover;

class LeaveApproverGrant
{
    public function allows(string $userId, string $companyId, ?int $level = null): bool
    {
        return LeaveApprover::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->when($level !== null, fn ($query) => $query->where('approval_level', $level))
            ->exists();
    }

    /**
     * @return list<int>
     */
    public function levels(string $userId, string $companyId): array
    {
        return LeaveApprover::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->orderBy('approval_level')
            ->pluck('approval_level')
            ->map(fn ($level): int => (int) $level)
            ->all();
    }
}
