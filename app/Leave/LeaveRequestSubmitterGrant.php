<?php

namespace App\Leave;

use App\Models\LeaveRequestSubmitter;

class LeaveRequestSubmitterGrant
{
    public function allows(string $userId, string $companyId): bool
    {
        return LeaveRequestSubmitter::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->exists();
    }
}
