<?php

namespace App\Console\Commands;

use App\Console\LocalTestDatabaseGuard;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuthorizeEmployeeManagement extends Command
{
    protected $signature = 'hrms:authorize-employee-management
        {--email= : Exact email of an existing user}
        {--company= : Existing company id}
        {--operation= : grant or revoke}
        {--database= : Required confirmation of the target: proedge_new_hrms_test}';

    protected $description = 'Grant or revoke the employee-management flag on one active company membership. Local only. This is not a role hierarchy.';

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
            $membership = CompanyMembership::query()
                ->where('user_id', $user->id)
                ->where('company_id', $company->id)
                ->lockForUpdate()
                ->first();
            if (! $membership instanceof CompanyMembership || $membership->status !== 'active') {
                return 'no_active_membership';
            }
            $previous = (bool) $membership->can_manage_employees;
            if ($previous === $grant) {
                return 'unchanged';
            }
            $membership->can_manage_employees = $grant;
            $membership->save();
            AuditEvent::query()->create([
                'company_id' => $company->id,
                'subject_kind' => AuditEvent::SUBJECT_COMPANY_MEMBERSHIP,
                'subject_id' => $membership->id,
                'action_kind' => $grant ? AuditEvent::ACTION_EMPLOYEE_MANAGEMENT_GRANTED : AuditEvent::ACTION_EMPLOYEE_MANAGEMENT_REVOKED,
                'acting_user_id' => null,
                'acted_at' => now(),
                'previous_value' => ['can_manage_employees' => $previous],
                'new_value' => ['can_manage_employees' => $grant, 'operation' => $grant ? 'grant' : 'revoke', 'user_id' => $user->id, 'company_id' => $company->id],
                'reason' => 'Console command hrms:authorize-employee-management',
            ]);

            return 'changed';
        });

        if ($result === 'no_active_membership') {
            $this->error('That user does not have an active membership in that company. Nothing was changed.');

            return self::FAILURE;
        }
        $state = $grant ? 'granted' : 'revoked';
        $this->info($result === 'unchanged'
            ? 'Employee management was already '.$state.' for '.$user->email.' in '.$company->company_name.'. Nothing was changed.'
            : 'Employee management '.$state.' for '.$user->email.' in '.$company->company_name.'. No other membership was changed.');

        return self::SUCCESS;
    }
}
