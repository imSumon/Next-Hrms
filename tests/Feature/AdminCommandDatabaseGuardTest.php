<?php

namespace Tests\Feature;

use App\Console\LocalTestDatabaseGuard;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * M4-B4H-02: one shared database guard for hrms:provision-dev-user,
 * hrms:authorize-attendance-payroll-action and hrms:authorize-employee-management.
 * All writes happen inside the DatabaseTransactions rollback.
 */
class AdminCommandDatabaseGuardTest extends EmployeeDatabaseTestCase
{
    private const DB = 'proedge_new_hrms_test';

    private const PROMPT = 'Password for this user (hidden, at least 12 characters)';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(self::DB, DB::selectOne('select current_database() as d')->d);
        $this->app['env'] = 'local';
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    public function test_every_command_is_refused_without_or_with_a_wrong_confirmation_and_writes_nothing(): void
    {
        [$company, $member] = $this->member();
        $before = $this->counts();
        foreach ([null, '', 'proedge_new_hrms', 'proedge_new_hrms_uat', 'production', 'PROEDGE_NEW_HRMS_TEST', ' proedge_new_hrms_test'] as $confirmation) {
            foreach ($this->invocations($company, $member, $confirmation) as $label => [$command, $options]) {
                $this->artisan($command, $options)
                    ->expectsOutputToContain('Confirm the target with --database=proedge_new_hrms_test')
                    ->assertFailed();
            }
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_a_configured_database_that_is_not_the_test_database_is_refused_even_with_the_right_confirmation(): void
    {
        [$company, $member] = $this->member();
        $before = $this->counts();
        $connection = DB::connection();
        $connection->setDatabaseName('proedge_new_hrms');
        try {
            foreach ($this->invocations($company, $member, self::DB) as $label => [$command, $options]) {
                $this->artisan($command, $options)
                    ->expectsOutputToContain('the configured database is not proedge_new_hrms_test')
                    ->assertFailed();
            }
        } finally {
            $connection->setDatabaseName(self::DB);
        }
        $this->assertSame($before, $this->counts());
        $this->assertNull(LocalTestDatabaseGuard::adminRefusal(self::DB));
        $this->assertNotNull(LocalTestDatabaseGuard::adminRefusal('proedge_new_hrms'));
    }

    public function test_a_valid_confirmation_keeps_each_command_working_as_before(): void
    {
        [$company, $member] = $this->member();

        $this->artisan('hrms:provision-dev-user', ['--database' => self::DB, '--name' => 'Synthetic Guarded', '--email' => 'guarded-'.Str::ulid().'@example.test', '--company' => $company->id])
            ->expectsQuestion(self::PROMPT, 'synthetic-guarded-passphrase')
            ->assertSuccessful();

        $this->artisan('hrms:authorize-attendance-payroll-action', ['--database' => self::DB, '--email' => $member->email, '--company' => $company->id, '--action' => AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS])
            ->assertSuccessful();
        $this->assertSame(1, AttendancePayrollActionGrant::query()->where('user_id', $member->id)->where('company_id', $company->id)->count());

        $this->artisan('hrms:authorize-employee-management', ['--database' => self::DB, '--email' => $member->email, '--company' => $company->id, '--operation' => 'grant'])
            ->assertSuccessful();
        $this->assertTrue(CompanyMembership::query()->where('user_id', $member->id)->where('company_id', $company->id)->sole()->can_manage_employees);
    }

    public function test_environment_restrictions_still_apply_before_the_database_guard(): void
    {
        [$company, $member] = $this->member();
        $before = $this->counts();
        $this->app['env'] = 'production';
        foreach ($this->invocations($company, $member, self::DB) as $label => [$command, $options]) {
            $this->artisan($command, $options)->expectsOutputToContain('APP_ENV')->assertFailed();
        }
        $this->assertSame($before, $this->counts());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    private function invocations(Company $company, User $member, ?string $confirmation): array
    {
        $database = $confirmation === null ? [] : ['--database' => $confirmation];

        return [
            'provision' => ['hrms:provision-dev-user', $database + ['--name' => 'Synthetic Blocked', '--email' => 'blocked-'.Str::ulid().'@example.test', '--company' => $company->id, '--password' => 'synthetic-blocked-passphrase']],
            'action grant' => ['hrms:authorize-attendance-payroll-action', $database + ['--email' => $member->email, '--company' => $company->id, '--action' => AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS]],
            'employee management' => ['hrms:authorize-employee-management', $database + ['--email' => $member->email, '--company' => $company->id, '--operation' => 'grant']],
        ];
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function member(): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Guard Company', 'status' => 'Active']);
        $user = User::query()->create(['name' => 'Synthetic Guard Member', 'email' => 'guard-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false, 'can_manage_organization_masters' => false]);

        return [$company, $user];
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (['users', 'company_memberships', 'attendance_payroll_action_grants', 'audit_events'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
