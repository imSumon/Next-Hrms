<?php

namespace App\Console\Commands;

use App\Audit\ConsoleProvenance;
use App\Console\LocalTestDatabaseGuard;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B M4-B4H-04: deactivate one company membership, audited. Only
 * "inactive" is accepted; there is deliberately no reactivation path here.
 * The user, other memberships, grants and historical audit records are kept.
 */
class SetMembershipStatus extends Command
{
    protected $signature = 'hrms:set-membership-status
        {--email= : Exact email of an existing user}
        {--company= : Existing company id}
        {--status= : Only inactive is accepted}
        {--reason= : Required reason for the deactivation}
        {--database= : Required confirmation of the target: proedge_new_hrms_test}';

    protected $description = 'Deactivate one company membership with an audited reason. Local only. Does not reactivate, delete users or change grants.';

    public function handle(): int
    {
        if (! $this->laravel->environment('local')) {
            $this->error('This command runs only when APP_ENV is local.');

            return self::FAILURE;
        }
        $refusal = LocalTestDatabaseGuard::adminRefusal($this->option('database'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $email = trim((string) $this->option('email'));
        $companyId = trim((string) $this->option('company'));
        $status = trim((string) $this->option('status'));
        $reason = trim((string) $this->option('reason'));
        if ($status !== 'inactive') {
            $this->error('Only --status=inactive is supported. This command does not reactivate memberships. Nothing was changed.');

            return self::FAILURE;
        }
        if ($email === '' || $companyId === '') {
            $this->error('Email and company id are required. Nothing was changed.');

            return self::FAILURE;
        }
        if ($reason === '' || mb_strlen($reason) > 1000) {
            $this->error('A deactivation reason (at most 1000 characters) is required. Nothing was changed.');

            return self::FAILURE;
        }

        $users = User::query()->whereRaw('lower(email) = lower(?)', [$email])->get();
        if ($users->count() !== 1) {
            $this->error($users->isEmpty() ? 'That user does not exist. Nothing was changed.' : 'More than one user matches that email. Nothing was changed.');

            return self::FAILURE;
        }
        $company = Company::query()->find($companyId);
        if (! $company instanceof Company) {
            $this->error('That company does not exist. Nothing was changed.');

            return self::FAILURE;
        }

        $user = $users->first();
        $result = DB::transaction(function () use ($user, $company, $reason): string {
            $membership = CompanyMembership::query()
                ->where('user_id', $user->id)
                ->where('company_id', $company->id)
                ->lockForUpdate()
                ->first();
            if (! $membership instanceof CompanyMembership) {
                return 'no_membership';
            }
            $previous = (string) $membership->status;
            if ($previous === 'inactive') {
                return 'unchanged';
            }
            $membership->status = 'inactive';
            $membership->save();
            // The console has no authenticated operator: no acting user is claimed.
            AuditEvent::query()->create([
                'company_id' => $company->id,
                'subject_kind' => AuditEvent::SUBJECT_COMPANY_MEMBERSHIP,
                'subject_id' => $membership->id,
                'action_kind' => AuditEvent::ACTION_MEMBERSHIP_DEACTIVATED,
                'acting_user_id' => null,
                'acted_at' => now(),
                'previous_value' => ['status' => $previous],
                'new_value' => [
                    'status' => 'inactive',
                    'operation' => 'deactivate',
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                ] + ConsoleProvenance::context('hrms:set-membership-status'),
                'reason' => $reason,
            ]);

            return 'changed';
        });

        if ($result === 'no_membership') {
            $this->error('That user has no membership in that company. Nothing was changed.');

            return self::FAILURE;
        }
        $this->info($result === 'unchanged'
            ? 'The membership of '.$user->email.' in '.$company->company_name.' was already inactive. Nothing was changed.'
            : 'Membership of '.$user->email.' in '.$company->company_name.' deactivated. No other membership, grant or record was changed.');

        return self::SUCCESS;
    }
}
