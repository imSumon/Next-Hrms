<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B3C: hrms:provision-dev-user --manage-organization-masters.
 * Every write is rolled back by DatabaseTransactions on proedge_new_hrms_test.
 */
class ProvisionDevUserOrganizationMastersTest extends EmployeeDatabaseTestCase
{
    private const PASSWORD = 'synthetic-passphrase-1';

    private const HIDDEN_PASSWORD = 'synthetic-hidden-passphrase-2';

    private const PROMPT = 'Password for this user (hidden, at least 12 characters)';

    private const GRANT_TABLES = [
        'attendance_payroll_action_grants', 'leave_approvers', 'leave_balance_confirmers', 'leave_cancellation_reviewers',
        'leave_position_writers', 'leave_request_submitters', 'punch_recording_writers',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
    }

    public function test_without_the_new_option_behaviour_is_unchanged(): void
    {
        $company = $this->company('Synthetic Plain Workshop');
        // Still refused outside local, even against the test database.
        $this->provision('plain@example.test', $company->id)->assertFailed();
        $this->assertNull(User::query()->where('email', 'plain@example.test')->first());

        $this->app['env'] = 'local';
        try {
            $this->provision('plain@example.test', $company->id)
                ->doesntExpectOutputToContain('Organization-master user id')
                ->assertSuccessful();
        } finally {
            $this->app['env'] = 'testing';
        }
        $membership = $this->membershipFor('plain@example.test');
        $this->assertFalse($membership->can_manage_employees);
        $this->assertFalse($membership->can_manage_organization_masters);
    }

    public function test_the_organization_master_flag_is_granted_only_when_requested_and_only_for_that_company(): void
    {
        $company = $this->company('Synthetic Importer Workshop');
        $other = $this->company('Synthetic Other Workshop');
        $grantsBefore = $this->grantCounts();
        $auditsBefore = DB::table('audit_events')->count();
        $otherMembershipsBefore = CompanyMembership::query()->where('company_id', $other->id)->count();

        $this->provision('importer@example.test', $company->id, ['--manage-organization-masters' => true])
            ->expectsOutputToContain('Organization-master user id: ')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $user = User::query()->where('email', 'importer@example.test')->sole();
        $memberships = CompanyMembership::query()->where('user_id', $user->id)->get();
        $this->assertCount(1, $memberships);
        $this->assertSame($company->id, $memberships[0]->company_id);
        $this->assertSame('active', $memberships[0]->status);
        $this->assertTrue($memberships[0]->can_manage_organization_masters);
        $this->assertFalse($memberships[0]->can_manage_employees);
        // No attendance, payroll, leave or punch grant and no other company. One audit event records the
        // provisioned membership and its flags, with no acting user and unverified console provenance (M4-B4G).
        $this->assertSame($grantsBefore, $this->grantCounts());
        $this->assertSame($otherMembershipsBefore, CompanyMembership::query()->where('company_id', $other->id)->count());
        $this->assertSame($auditsBefore + 1, DB::table('audit_events')->count());
        $event = \App\Models\AuditEvent::query()->where('subject_id', $memberships[0]->id)->sole();
        $this->assertSame(\App\Models\AuditEvent::ACTION_MEMBERSHIP_PROVISIONED, $event->action_kind);
        $this->assertNull($event->acting_user_id);
        $this->assertSame($company->id, $event->company_id);
        $this->assertTrue($event->new_value['can_manage_organization_masters']);
        $this->assertFalse($event->new_value['can_manage_employees']);
        $this->assertSame('unauthenticated_console', $event->new_value['console']['operator_identity']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($event->new_value).$event->reason);

        // Employee management is granted only when also requested explicitly.
        $this->provision('importer-hr@example.test', $company->id, ['--manage-organization-masters' => true, '--manage-employees' => true])->assertSuccessful();
        $both = $this->membershipFor('importer-hr@example.test');
        $this->assertTrue($both->can_manage_organization_masters);
        $this->assertTrue($both->can_manage_employees);
    }

    public function test_repeating_provisioning_does_not_duplicate_or_change_existing_permissions(): void
    {
        $company = $this->company('Synthetic Repeat Workshop');
        $this->provision('repeat@example.test', $company->id, ['--manage-organization-masters' => true])->assertSuccessful();
        $existing = CompanyMembership::query()->get()->map->only(['id', 'user_id', 'company_id', 'status', 'can_manage_employees', 'can_manage_organization_masters'])->all();
        $users = User::query()->count();

        $this->provision('Repeat@Example.test', $company->id, ['--manage-organization-masters' => true, '--manage-employees' => true])
            ->expectsOutputToContain('already in use')
            ->assertFailed();

        $this->assertSame($users, User::query()->count());
        $this->assertEquals($existing, CompanyMembership::query()->get()->map->only(['id', 'user_id', 'company_id', 'status', 'can_manage_employees', 'can_manage_organization_masters'])->all());
    }

    public function test_unknown_companies_other_databases_and_other_environments_are_refused(): void
    {
        $users = User::query()->count();
        $memberships = CompanyMembership::query()->count();

        $this->provision('nocompany@example.test', '01ARZ3NDEKTSV4RRFFQ69G5FAV', ['--manage-organization-masters' => true])
            ->expectsOutputToContain('does not exist')
            ->assertFailed();

        $company = $this->company('Synthetic Guard Workshop');
        $connection = DB::connection();
        foreach (['proedge_new_hrms', 'proedge_new_hrms_uat'] as $name) {
            $connection->setDatabaseName($name);
            try {
                $this->provision('guard@example.test', $company->id, ['--manage-organization-masters' => true])
                    ->expectsOutputToContain('the configured database is not proedge_new_hrms_test')
                    ->assertFailed();
            } finally {
                $connection->setDatabaseName('proedge_new_hrms_test');
            }
        }

        $this->app['env'] = 'production';
        try {
            $this->provision('guard@example.test', $company->id, ['--manage-organization-masters' => true])
                ->expectsOutputToContain('APP_ENV is local or testing')
                ->assertFailed();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($users, User::query()->count());
        $this->assertSame($memberships, CompanyMembership::query()->count());
    }

    public function test_the_importer_password_can_be_entered_through_a_hidden_prompt(): void
    {
        $company = $this->company('Synthetic Hidden Prompt Workshop');
        $this->artisan('hrms:provision-dev-user', $this->withoutPassword('hidden@example.test', $company->id))
            ->expectsQuestion(self::PROMPT, self::HIDDEN_PASSWORD)
            ->doesntExpectOutputToContain(self::HIDDEN_PASSWORD)
            ->expectsOutputToContain('Organization-master user id: ')
            ->assertSuccessful();

        $user = User::query()->where('email', 'hidden@example.test')->sole();
        $stored = (string) DB::table('users')->where('id', $user->id)->value('password');
        $this->assertNotSame(self::HIDDEN_PASSWORD, $stored);
        $this->assertTrue(Hash::check(self::HIDDEN_PASSWORD, $stored));
        $this->assertTrue($this->membershipFor('hidden@example.test')->can_manage_organization_masters);
    }

    public function test_a_short_or_empty_hidden_password_is_refused_without_creating_anything(): void
    {
        $company = $this->company('Synthetic Short Password Workshop');
        $users = User::query()->count();
        $memberships = CompanyMembership::query()->count();
        foreach (['short-pass', ''] as $answer) {
            $this->artisan('hrms:provision-dev-user', $this->withoutPassword('short@example.test', $company->id))
                ->expectsQuestion(self::PROMPT, $answer)
                ->doesntExpectOutputToContain('short-pass')
                ->assertFailed();
        }
        $this->assertSame($users, User::query()->count());
        $this->assertSame($memberships, CompanyMembership::query()->count());
    }

    public function test_non_interactive_runs_without_a_password_are_refused_without_waiting(): void
    {
        $company = $this->company('Synthetic Non Interactive Workshop');
        $users = User::query()->count();
        $this->artisan('hrms:provision-dev-user', $this->withoutPassword('batch@example.test', $company->id) + ['--no-interaction' => true])
            ->expectsOutputToContain('non-interactive runs need --password')
            ->assertFailed();
        $this->assertSame($users, User::query()->count());
    }

    public function test_without_the_option_a_missing_password_uses_the_hidden_prompt_too(): void
    {
        $company = $this->company('Synthetic Prompt Workshop');
        $this->app['env'] = 'local';
        try {
            $options = $this->withoutPassword('prompted@example.test', $company->id);
            unset($options['--manage-organization-masters']);
            // M4-B4G: every provisioning asks with hidden input when --password is omitted.
            $this->artisan('hrms:provision-dev-user', $options)
                ->expectsQuestion(self::PROMPT, self::HIDDEN_PASSWORD)
                ->doesntExpectOutputToContain(self::HIDDEN_PASSWORD)
                ->doesntExpectOutputToContain('shell history')
                ->assertSuccessful();
            // A missing name is still refused before any prompt.
            $missing = $this->withoutPassword('noname@example.test', $company->id);
            unset($missing['--manage-organization-masters'], $missing['--name']);
            $this->artisan('hrms:provision-dev-user', $missing)
                ->expectsOutputToContain('Name, email, password, and company are required.')
                ->assertFailed();
            // Supplying --password still works but warns about exposure.
            $this->provision('cli-password@example.test', $company->id)
                ->expectsOutputToContain('can appear in shell history')
                ->assertSuccessful();
        } finally {
            $this->app['env'] = 'testing';
        }
        $user = User::query()->where('email', 'prompted@example.test')->sole();
        $this->assertTrue(Hash::check(self::HIDDEN_PASSWORD, (string) DB::table('users')->where('id', $user->id)->value('password')));
        $membership = $this->membershipFor('prompted@example.test');
        $this->assertFalse($membership->can_manage_employees);
        $this->assertFalse($membership->can_manage_organization_masters);
        $this->assertNull(User::query()->where('email', 'noname@example.test')->first());
    }

    public function test_the_database_restriction_applies_before_any_prompt(): void
    {
        $company = $this->company('Synthetic Prompt Guard Workshop');
        $users = User::query()->count();
        $connection = DB::connection();
        $connection->setDatabaseName('proedge_new_hrms');
        try {
            // No expectsQuestion: an unexpected prompt would fail this test.
            $this->artisan('hrms:provision-dev-user', $this->withoutPassword('promptguard@example.test', $company->id))
                ->expectsOutputToContain('the configured database is not proedge_new_hrms_test')
                ->assertFailed();
        } finally {
            $connection->setDatabaseName('proedge_new_hrms_test');
        }
        $this->assertSame($users, User::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function withoutPassword(string $email, string $companyId): array
    {
        return ['--database' => 'proedge_new_hrms_test', '--name' => 'Synthetic Importer', '--email' => $email, '--company' => $companyId, '--manage-organization-masters' => true];
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function provision(string $email, string $companyId, array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('hrms:provision-dev-user', ['--database' => 'proedge_new_hrms_test', 
            '--name' => 'Synthetic Importer',
            '--email' => $email,
            '--password' => self::PASSWORD,
            '--company' => $companyId,
        ] + $extra);
    }

    private function membershipFor(string $email): CompanyMembership
    {
        $user = User::query()->where('email', $email)->sole();

        return CompanyMembership::query()->where('user_id', $user->id)->sole();
    }

    /**
     * @return array<string, int>
     */
    private function grantCounts(): array
    {
        $counts = [];
        foreach (self::GRANT_TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
