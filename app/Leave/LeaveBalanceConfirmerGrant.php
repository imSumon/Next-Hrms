<?php

namespace App\Leave;

use App\Models\LeaveBalanceConfirmer;

class LeaveBalanceConfirmerGrant
{
    public function allows(string $userId, string $companyId): bool
    {
        return LeaveBalanceConfirmer::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->exists();
    }
}
