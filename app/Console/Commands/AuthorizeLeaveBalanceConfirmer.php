<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\LeaveBalanceConfirmer;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuthorizeLeaveBalanceConfirmer extends Command
{
    protected $signature = 'hrms:authorize-leave-balance-confirmer
        {--email= : Exact email of an existing user}
        {--company= : Existing company id}
        {--operation= : grant or revoke}';

    protected $description = 'Grant or revoke the company-scoped leave balance confirmer grant. Local only and audited. Membership flags and job titles confer no confirmation authority.';

    public function handle(): int
    {
        if (! $this->laravel->environment('local')) {
            $this->error('This command runs only when APP_ENV is local.');

            return self::FAILURE;
        }

        $email = trim((string) $this->option('email'));
        $companyId = trim((string) $this->option('company'));
        $operation = trim((string) $this->option('operation'));
        if ($email === '' || $companyId === '' || ! in_array($operation, ['grant', 'revoke'], true)) {
            $this->error('Email, company id, and an operation of grant or revoke are required.');

            return self::FAILURE;
        }

        $users = User::query()->whereRaw('lower(email) = lower(?)', [$email])->get();
        if ($users->count() !== 1) {
            $this->error($users->isEmpty() ? 'That user does not exist. This command does not create users.' : 'More than one user matches that email. Nothing was changed.');

            return self::FAILURE;
        }
        $company = Company::query()->find($companyId);
        if (! $company instanceof Company || $company->status !== 'Active') {
            $this->error('That company does not exist or is not active. This command does not create companies.');

            return self::FAILURE;
        }

        $user = $users->first();
        $grant = $operation === 'grant';
        $result = DB::transaction(function () use ($user, $company, $grant): string {
            $hasMembership = CompanyMembership::query()
                ->where('user_id', $user->id)
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->exists();
            if ($grant && ! $hasMembership) {
                return 'no_active_membership';
            }
            Company::query()->whereKey($company->id)->lockForUpdate()->first();
            $existing = LeaveBalanceConfirmer::query()->where('user_id', $user->id)->where('company_id', $company->id)->exists();
            if ($existing === $grant) {
                return 'unchanged';
            }
            if ($grant) {
                LeaveBalanceConfirmer::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
            } else {
                LeaveBalanceConfirmer::query()->where('user_id', $user->id)->where('company_id', $company->id)->delete();
            }
            AuditEvent::query()->create([
                'company_id' => $company->id,
                'subject_kind' => AuditEvent::SUBJECT_LEAVE_BALANCE_CONFIRMER,
                'subject_id' => $user->id,
                'action_kind' => $grant ? AuditEvent::ACTION_LEAVE_BALANCE_CONFIRMER_GRANTED : AuditEvent::ACTION_LEAVE_BALANCE_CONFIRMER_REVOKED,
                'acting_user_id' => null,
                'acted_at' => now(),
                'previous_value' => ['leave_balance_confirmer' => ! $grant],
                'new_value' => ['leave_balance_confirmer' => $grant, 'operation' => $grant ? 'grant' : 'revoke', 'user_id' => $user->id, 'company_id' => $company->id],
                'reason' => 'Console command hrms:authorize-leave-balance-confirmer',
            ]);

            return 'changed';
        });

        if ($result === 'no_active_membership') {
            $this->error('That user does not have an active membership in that company. Nothing was changed.');

            return self::FAILURE;
        }
        $state = $grant ? 'granted' : 'revoked';
        $this->info($result === 'unchanged'
            ? 'The leave balance confirmer grant was already '.$state.' for '.$user->email.' in '.$company->company_name.'. Nothing was changed.'
            : 'The leave balance confirmer grant was '.$state.' for '.$user->email.' in '.$company->company_name.'. No other company was changed.');

        return self::SUCCESS;
    }
}
