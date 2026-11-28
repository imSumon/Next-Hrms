<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\LeaveApprover;
use Illuminate\Support\Facades\DB;

class AuthorizeLeaveApprover extends LocalCompanyGrantCommand
{
    protected $signature = 'hrms:authorize-leave-approver
        {--email= : Exact email of an existing user}
        {--company= : Existing company id}
        {--level= : Approval level, 1 or 2}
        {--operation= : grant or revoke}';

    protected $description = 'Grant or revoke a company-scoped leave approver grant for one approval level. Local only and audited.';

    public function handle(): int
    {
        if (! $this->localOnly()) {
            return self::FAILURE;
        }
        $operation = trim((string) $this->option('operation'));
        $level = (int) $this->option('level');
        if (trim((string) $this->option('email')) === '' || ! in_array($level, [1, 2], true) || ! in_array($operation, ['grant', 'revoke'], true)) {
            $this->error('Email, company id, a level of 1 or 2, and an operation of grant or revoke are required.');

            return self::FAILURE;
        }
        $company = $this->activeCompany(trim((string) $this->option('company')));
        $grant = $operation === 'grant';
        $user = $company === null ? null : $this->memberUser(trim((string) $this->option('email')), $company, $grant);
        if ($user === null) {
            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($company, $user, $level, $grant): bool {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();
            $scope = LeaveApprover::query()->where('company_id', $company->id)->where('user_id', $user->id)->where('approval_level', $level);
            if ($scope->exists() === $grant) {
                return false;
            }
            $grant
                ? LeaveApprover::query()->insert(['company_id' => $company->id, 'user_id' => $user->id, 'approval_level' => $level, 'authorized_at' => now()])
                : $scope->delete();
            $this->auditGrant($company, AuditEvent::SUBJECT_LEAVE_GRANT, $user->id, $grant ? AuditEvent::ACTION_LEAVE_APPROVER_GRANTED : AuditEvent::ACTION_LEAVE_APPROVER_REVOKED,
                ['leave_approver_level_'.$level => ! $grant],
                ['leave_approver_level_'.$level => $grant, 'user_id' => $user->id, 'company_id' => $company->id, 'approval_level' => $level]);

            return true;
        });

        $this->info(($changed ? 'Leave approver level '.$level.' '.($grant ? 'granted' : 'revoked') : 'Nothing changed: leave approver level '.$level.' was already '.($grant ? 'granted' : 'revoked'))
            .' for '.$user->email.' in '.$company->company_name.'.');

        return self::SUCCESS;
    }
}
