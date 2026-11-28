<?php

namespace App\Leave;

use App\Models\LeaveCancellationReviewer;

class LeaveCancellationReviewerGrant
{
    public function allows(string $userId, string $companyId): bool
    {
        return LeaveCancellationReviewer::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->exists();
    }
}
