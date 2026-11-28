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

class ProvisionDevUser extends Command
{
    protected $signature = 'hrms:provision-dev-user
        {--name= : Display name}
        {--email= : Sign-in email}
        {--password= : Password supplied at the command line}
        {--company= : Existing company id}
        {--manage-employees : Grant the employee-module write flag for that one company}
        {--manage-organization-masters : Grant the organization-master flag for that one company (proedge_new_hrms_test only)}
        {--database= : Required confirmation of the target: proedge_new_hrms_test}';

    protected $description = 'Create one local development user and one company membership';


    public function handle(): int
    {
        $organizationMasters = (bool) $this->option('manage-organization-masters');
        if ($organizationMasters) {
            // Test-only importer use case: local or testing environment, and both the
            // configured and the actual PostgreSQL database must be the test database.
            if (! $this->laravel->environment(['local', 'testing'])) {
                $this->error('The organization-master option runs only when APP_ENV is local or testing.');

                return self::FAILURE;
            }
        } elseif (! $this->laravel->environment('local')) {
            $this->error('This command runs only when APP_ENV is local.');

            return self::FAILURE;
        }
        // Shared guard: explicit --database confirmation, configured and actual database checked before any prompt or write.
        $refusal = LocalTestDatabaseGuard::adminRefusal($this->option('database'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));
        $email = strtolower(trim((string) $this->option('email')));
        $password = (string) $this->option('password');
        $companyId = trim((string) $this->option('company'));

        if ($name !== '' && $email !== '' && $companyId !== '') {
            if ($password === '') {
                // Hidden input instead of a command-line password, for every provisioning.
                // Never wait for input that cannot come; there is no default password.
                if (! $this->input->isInteractive()) {
                    $this->error('Supply the password interactively (hidden prompt) or with --password; non-interactive runs need --password.');

                    return self::FAILURE;
                }
                $password = (string) $this->secret('Password for this user (hidden, at least 12 characters)');
            } else {
                $this->warn('A password given with --password can appear in shell history and process lists. Omit it to use the hidden prompt.');
            }
        }

        if ($name === '' || $email === '' || $password === '' || $companyId === '') {
            $this->error('Name, email, password, and company are required.');

            return self::FAILURE;
        }

        if (strlen($password) < 12) {
            $this->error('The password must be at least 12 characters.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error('That email is already in use. This command does not change an existing user.');

            return self::FAILURE;
        }

        $company = Company::query()->find($companyId);
        if ($company === null) {
            $this->error('That company does not exist. This command does not create companies.');

            return self::FAILURE;
        }

        $manageEmployees = (bool) $this->option('manage-employees');
        $user = DB::transaction(function () use ($name, $email, $password, $company, $manageEmployees, $organizationMasters): User {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);
            $membership = CompanyMembership::query()->create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'status' => 'active',
                'can_manage_employees' => $manageEmployees,
                'can_manage_organization_masters' => $organizationMasters,
            ]);
            // The console has no authenticated operator: no acting user is claimed.
            AuditEvent::query()->create([
                'company_id' => $company->id,
                'subject_kind' => AuditEvent::SUBJECT_COMPANY_MEMBERSHIP,
                'subject_id' => $membership->id,
                'action_kind' => AuditEvent::ACTION_MEMBERSHIP_PROVISIONED,
                'acting_user_id' => null,
                'acted_at' => now(),
                'previous_value' => null,
                'new_value' => [
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'status' => 'active',
                    'can_manage_employees' => $manageEmployees,
                    'can_manage_organization_masters' => $organizationMasters,
                ] + ConsoleProvenance::context('hrms:provision-dev-user'),
                'reason' => 'Console command hrms:provision-dev-user',
            ]);

            return $user;
        });

        $this->info('Development user created for one company.');
        if ($organizationMasters) {
            // The user id is not a credential; it is what --actor needs. The password is never printed.
            $this->line('Organization-master user id: '.$user->id);
        }

        return self::SUCCESS;
    }
}
