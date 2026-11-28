<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\LeaveRequestSubmitter;
use Illuminate\Support\Facades\DB;

class AuthorizeLeaveRequestSubmitter extends LocalCompanyGrantCommand
{
    protected $signature = 'hrms:authorize-leave-request-submitter
        {--email= : Exact email of an existing user}
        {--company= : Existing company id}
        {--operation= : grant or revoke}';

    protected $description = 'Grant or revoke the company-scoped HR-assisted leave submission grant. Local only and audited. The leave-position writer grant does not confer it.';

    public function handle(): int
    {
        if (! $this->localOnly()) {
            return self::FAILURE;
        }
        $operation = trim((string) $this->option('operation'));
        if (trim((string) $this->option('email')) === '' || ! in_array($operation, ['grant', 'revoke'], true)) {
            $this->error('Email, company id, and an operation of grant or revoke are required.');

            return self::FAILURE;
        }
        $company = $this->activeCompany(trim((string) $this->option('company')));
        $grant = $operation === 'grant';
        $user = $company === null ? null : $this->memberUser(trim((string) $this->option('email')), $company, $grant);
        if ($user === null) {
            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($company, $user, $grant): bool {
            Company::query()->whereKey($company->id)->lockForUpdate()->first();
            $scope = LeaveRequestSubmitter::query()->where('company_id', $company->id)->where('user_id', $user->id);
            if ($scope->exists() === $grant) {
                return false;
            }
            $grant
                ? LeaveRequestSubmitter::query()->insert(['company_id' => $company->id, 'user_id' => $user->id, 'authorized_at' => now()])
                : $scope->delete();
            $this->auditGrant($company, AuditEvent::SUBJECT_LEAVE_GRANT, $user->id, $grant ? AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTER_GRANTED : AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTER_REVOKED,
                ['leave_request_submitter' => ! $grant],
                ['leave_request_submitter' => $grant, 'user_id' => $user->id, 'company_id' => $company->id]);

            return true;
        });

        $this->info(($changed ? 'Leave request submitter grant '.($grant ? 'granted' : 'revoked') : 'Nothing changed: the leave request submitter grant was already '.($grant ? 'granted' : 'revoked'))
            .' for '.$user->email.' in '.$company->company_name.'.');

        return self::SUCCESS;
    }
}
