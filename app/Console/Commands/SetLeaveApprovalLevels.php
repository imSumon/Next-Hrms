<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\LeaveApprovalSetting;
use Illuminate\Support\Facades\DB;

class SetLeaveApprovalLevels extends LocalCompanyGrantCommand
{
    protected $signature = 'hrms:set-leave-approval-levels
        {--company= : Existing company id}
        {--levels= : 1 or 2 ordered approval levels}';

    protected $description = 'Set the number of ordered leave approval levels for one company. Local only and audited. Existing requests keep the levels they were submitted with.';

    public function handle(): int
    {
        if (! $this->localOnly()) {
            return self::FAILURE;
        }
        $levels = (int) $this->option('levels');
        if (! in_array($levels, [1, 2], true)) {
            $this->error('Company id and levels of 1 or 2 are required.');

            return self::FAILURE;
        }
        $company = $this->activeCompany(trim((string) $this->option('company')));
        if ($company === null) {
            return self::FAILURE;
        }

        $previous = DB::transaction(function () use ($company, $levels): ?int {
            $setting = LeaveApprovalSetting::query()->whereKey($company->id)->lockForUpdate()->first();
            $previous = $setting?->approval_levels;
            if ($previous === $levels) {
                return $previous;
            }
            LeaveApprovalSetting::query()->updateOrCreate(['company_id' => $company->id], ['approval_levels' => $levels, 'updated_by_user_id' => null]);
            $this->auditGrant($company, AuditEvent::SUBJECT_LEAVE_APPROVAL_SETTING, $company->id, AuditEvent::ACTION_LEAVE_APPROVAL_LEVELS_SET,
                ['approval_levels' => $previous],
                ['approval_levels' => $levels]);

            return $previous;
        });

        $this->info($previous === $levels
            ? 'Nothing changed: '.$company->company_name.' already uses '.$levels.' leave approval level(s).'
            : $company->company_name.' now uses '.$levels.' leave approval level(s). Existing requests keep their submitted levels.');

        return self::SUCCESS;
    }
}
