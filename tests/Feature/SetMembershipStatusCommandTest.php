<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B4H-04: hrms:set-membership-status deactivates one membership,
 * audited, behind the shared database guard. All writes are rolled back.
 */
class SetMembershipStatusCommandTest extends EmployeeDatabaseTestCase
{
    private const DB = 'proedge_new_hrms_test';

    private const COMMAND = 'hrms:set-membership-status';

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

    public function test_a_valid_deactivation_changes_only_that_membership_and_is_audited_once(): void
    {
        [$company, $user, $membership] = $this->member();
        AttendancePayrollActionGrant::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS, 'authorized_at' => now()]);
        $users = User::query()->count();

        $this->run_(['--email' => strtoupper($user->email), '--company' => $company->id, '--reason' => '  UAT finished  '])
            ->expectsOutputToContain('deactivated')->assertSuccessful();

        $this->assertSame('inactive', $membership->fresh()->status);
        $this->assertSame($users, User::query()->count(), 'The user is never deleted.');
        $this->assertSame(1, AttendancePayrollActionGrant::query()->where('user_id', $user->id)->where('company_id', $company->id)->count(), 'Grants are not changed by this command.');

        $event = $this->events($membership)->sole();
        $this->assertSame(AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, $event->subject_kind);
        $this->assertSame($company->id, $event->company_id);
        $this->assertNull($event->acting_user_id, 'The console never claims an acting user.');
        $this->assertSame(['status' => 'active'], $event->previous_value);
        $this->assertSame('inactive', $event->new_value['status']);
        $this->assertSame('deactivate', $event->new_value['operation']);
        $this->assertSame($user->id, $event->new_value['user_id']);
        $this->assertSame('UAT finished', $event->reason);
        $this->assertSame('unauthenticated_console', $event->new_value['console']['operator_identity']);
        $this->assertSame(self::COMMAND, $event->new_value['console']['command']);
    }

    public function test_repeated_deactivation_is_idempotent_and_writes_no_second_event(): void
    {
        [$company, $user, $membership] = $this->member();
        $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'UAT finished'])->assertSuccessful();
        $audits = AuditEvent::query()->count();

        $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'Again'])
            ->expectsOutputToContain('already inactive')->assertSuccessful();

        $this->assertSame('inactive', $membership->fresh()->status);
        $this->assertSame($audits, AuditEvent::query()->count());
        $this->assertSame(1, $this->events($membership)->count());
    }

    public function test_missing_reason_wrong_database_wrong_status_and_unknown_targets_are_refused_without_writes(): void
    {
        [$company, $user, $membership] = $this->member();
        $otherCompany = Company::query()->create(['company_name' => 'Synthetic No Membership', 'status' => 'Active']);
        $before = $this->counts();

        $refusals = [
            'missing reason' => [['--email' => $user->email, '--company' => $company->id], 'reason'],
            'blank reason' => [['--email' => $user->email, '--company' => $company->id, '--reason' => '   '], 'reason'],
            'too long reason' => [['--email' => $user->email, '--company' => $company->id, '--reason' => str_repeat('x', 1001)], 'reason'],
            'reactivation' => [['--email' => $user->email, '--company' => $company->id, '--reason' => 'x', '--status' => 'active'], 'does not reactivate'],
            'missing status' => [['--email' => $user->email, '--company' => $company->id, '--reason' => 'x', '--status' => ''], 'Only --status=inactive'],
            'missing user' => [['--email' => 'nobody-'.Str::ulid().'@example.test', '--company' => $company->id, '--reason' => 'x'], 'user does not exist'],
            'missing company' => [['--email' => $user->email, '--company' => (string) Str::ulid(), '--reason' => 'x'], 'company does not exist'],
            'missing membership' => [['--email' => $user->email, '--company' => $otherCompany->id, '--reason' => 'x'], 'no membership in that company'],
        ];
        foreach ($refusals as $label => [$options, $message]) {
            $this->run_($options)->expectsOutputToContain($message)->assertFailed();
        }
        foreach ([null, 'proedge_new_hrms', 'proedge_new_hrms_uat', ' proedge_new_hrms_test'] as $confirmation) {
            $options = ['--email' => $user->email, '--company' => $company->id, '--status' => 'inactive', '--reason' => 'x'];
            if ($confirmation !== null) {
                $options['--database'] = $confirmation;
            }
            $this->artisan(self::COMMAND, $options)->expectsOutputToContain('Confirm the target with --database=proedge_new_hrms_test')->assertFailed();
        }
        $connection = DB::connection();
        $connection->setDatabaseName('proedge_new_hrms');
        try {
            $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'x'])
                ->expectsOutputToContain('the configured database is not proedge_new_hrms_test')->assertFailed();
        } finally {
            $connection->setDatabaseName(self::DB);
        }
        $this->app['env'] = 'production';
        try {
            $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'x'])->expectsOutputToContain('APP_ENV')->assertFailed();
        } finally {
            $this->app['env'] = 'local';
        }

        $this->assertSame('active', $membership->fresh()->status);
        $this->assertSame($before, $this->counts());
    }

    public function test_only_the_selected_company_membership_is_deactivated(): void
    {
        [$company, $user, $membership] = $this->member();
        $second = Company::query()->create(['company_name' => 'Synthetic Second Company', 'status' => 'Active']);
        $secondMembership = CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $second->id, 'status' => 'active', 'can_manage_employees' => false, 'can_manage_organization_masters' => false]);
        [, , $neighbour] = $this->member($company);

        $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'UAT finished'])->assertSuccessful();

        $this->assertSame('inactive', $membership->fresh()->status);
        $this->assertSame('active', $secondMembership->fresh()->status);
        $this->assertSame('active', $neighbour->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('company_id', $second->id)->count());
        $this->assertSame(0, $this->events($secondMembership)->count());
        $this->assertSame(0, $this->events($neighbour)->count());
    }

    public function test_an_inactive_membership_loses_company_session_access_and_its_grant_has_no_effect(): void
    {
        [$company, $user] = $this->member();
        AttendancePayrollActionGrant::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS, 'authorized_at' => now()]);

        $approvals = AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)->count();

        // HTTP requests run as 'testing' (Laravel skips CSRF only there); the command needs 'local'.
        $this->app['env'] = 'testing';
        // M2 (D-LOCAL-03): a single membership is no longer selected automatically.
        $this->actingAs($user)->getJson('/api/employees')->assertForbidden();
        $this->actingAs($user)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->actingAs($user)->getJson('/api/employees')->assertOk();
        // Active and granted: authorization passes; the empty artifact is then rejected (422), so no approval is recorded.
        $this->actingAs($user)->postJson('/api/initial-department-approvals', ['artifact' => '{}'])->assertUnprocessable();
        $this->actingAs($user)->post('/company', ['company_id' => $company->id])->assertSessionHasNoErrors()->assertRedirect('/session');
        $this->actingAs($user)->get('/company')->assertOk();
        $this->assertSame($approvals, AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)->count());

        $this->app['env'] = 'local';
        $this->run_(['--email' => $user->email, '--company' => $company->id, '--reason' => 'UAT finished'])->assertSuccessful();
        $this->app['env'] = 'testing';

        // The same signed-in session: every request re-checks the membership.
        $this->actingAs($user)->getJson('/api/employees')->assertForbidden();
        $this->actingAs($user)->postJson('/api/initial-department-approvals', ['artifact' => '{}'])->assertForbidden();
        $this->actingAs($user)->post('/company', ['company_id' => $company->id])->assertSessionHasErrors('company_id');
        $this->actingAs($user)->get('/company')->assertForbidden();
        $this->assertSame(0, AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)->where('acting_user_id', $user->id)->count());
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function run_(array $options): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan(self::COMMAND, $options + ['--database' => self::DB, '--status' => 'inactive']);
    }

    /**
     * @return array{0: Company, 1: User, 2: CompanyMembership}
     */
    private function member(?Company $company = null): array
    {
        $company ??= Company::query()->create(['company_name' => 'Synthetic Deactivation Company', 'status' => 'Active']);
        $user = User::query()->create(['name' => 'Synthetic Temporary Member', 'email' => 'temp-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        $membership = CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false, 'can_manage_organization_masters' => false]);

        return [$company, $user, $membership];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, AuditEvent>
     */
    private function events(CompanyMembership $membership): \Illuminate\Database\Eloquent\Collection
    {
        return AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_COMPANY_MEMBERSHIP)->where('subject_id', $membership->id)
            ->where('action_kind', AuditEvent::ACTION_MEMBERSHIP_DEACTIVATED)->get();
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
