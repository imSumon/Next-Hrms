<?php

namespace Tests\Feature;

use App\Http\Middleware\RequirePlatformPermission;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\User;
use App\Platform\PlatformAuthority;
use App\Platform\PlatformAuthorizationException;
use App\Platform\PlatformPermission;
use App\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\EmployeeDatabaseTestCase;

/**
 * M3-A (PLATFORM-AUTH-01, D1–D4): platform authorization foundation on
 * proedge_new_hrms_test. Every write is rolled back.
 */
class PlatformAuthorizationTest extends EmployeeDatabaseTestCase
{
    private PlatformAuthority $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
        $this->platform = app(PlatformAuthority::class);
    }

    private function user(string $label = 'Platform'): User
    {
        return User::query()->create([
            'name' => 'Synthetic '.$label,
            'email' => 'platform-'.strtolower((string) Str::ulid()).'@example.test',
            'password' => 'synthetic-passphrase-1',
        ]);
    }

    /** Direct insert, as the guarded bootstrap command does (the service never creates the first Super Admin). */
    private function superAdmin(): User
    {
        $user = $this->user('Super Admin');
        PlatformAdministrator::query()->create(['user_id' => $user->id, 'tier' => PlatformPermission::TIER_SUPER_ADMIN, 'status' => 'active']);

        return $user;
    }

    private function company(string $name = 'Synthetic Platform Co'): Company
    {
        return Company::query()->create(['company_name' => $name.' '.strtolower((string) Str::ulid()), 'status' => Company::STATUS_ACTIVE]);
    }

    private function member(Company $company, ?User $user = null): User
    {
        $user ??= $this->user('Member');
        CompanyMembership::query()->create([
            'user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active',
            'can_manage_employees' => true, 'can_manage_organization_masters' => false,
        ]);

        return $user;
    }

    /** Runs a statement that the database must refuse, inside a savepoint. */
    private function assertDatabaseRefuses(callable $statement, string $message): void
    {
        try {
            DB::transaction(function () use ($statement): void {
                $statement();
            });
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail('The database accepted a statement it must refuse: '.$message);
    }

    private function assertRefused(callable $operation, string $class = RuntimeException::class): void
    {
        try {
            $operation();
        } catch (RuntimeException $exception) {
            $this->assertInstanceOf($class, $exception);

            return;
        }
        $this->fail('The operation was not refused.');
    }

    public function test_super_admin_holds_every_key_and_delegated_tiers_hold_only_granted_keys(): void
    {
        $super = $this->superAdmin();
        $admin = $this->platform->appoint($super, $adminUser = $this->user('Platform Admin'), PlatformPermission::TIER_PLATFORM_ADMIN, 'M3-A test');
        $hr = $this->platform->appoint($super, $hrUser = $this->user('Platform HR Admin'), PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'M3-A test');

        $this->assertSame(PlatformPermission::ALL, $this->platform->permissions($super));
        $this->assertSame([], $this->platform->permissions($adminUser), 'Appointment alone grants nothing.');
        $this->assertSame([], $this->platform->permissions($hrUser));

        $this->platform->grant($super, $admin, PlatformPermission::COMPANIES_ONBOARD, 'M3-A test');
        $this->platform->grant($super, $hr, PlatformPermission::COMPANIES_VIEW, 'M3-A test');
        $this->platform->grant($super, $hr, PlatformPermission::AUDIT_READ, 'M3-A test');
        $this->platform->grant($super, $hr, PlatformPermission::AUDIT_READ, 'repeat is a no-op');

        $this->assertSame([PlatformPermission::COMPANIES_ONBOARD], $this->platform->permissions($adminUser));
        $this->assertSame([PlatformPermission::COMPANIES_VIEW, PlatformPermission::AUDIT_READ], $this->platform->permissions($hrUser));
        $this->assertTrue($this->platform->can($hrUser, PlatformPermission::AUDIT_READ));
        $this->assertFalse($this->platform->can($hrUser, PlatformPermission::COMPANIES_ONBOARD));
        $this->assertFalse($this->platform->can($super, 'platform.unknown'));

        $this->platform->revoke($super, $hr, PlatformPermission::AUDIT_READ, 'M3-A test');
        $this->assertSame([PlatformPermission::COMPANIES_VIEW], $this->platform->permissions($hrUser));

        $this->assertSame(6, PlatformAuditEvent::query()->whereIn('subject_id', [$admin->id, $hr->id])->count(), '2 appointments, 3 grants, 1 revocation; the repeat wrote nothing.');
    }

    public function test_company_users_and_inactive_platform_administrators_hold_no_platform_permission(): void
    {
        $company = $this->company();
        $hrManager = $this->member($company);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $hrManager->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $this->assertSame([], $this->platform->permissions($hrManager));
        $this->assertNull($this->platform->tier($hrManager));

        $super = $this->superAdmin();
        $second = $this->superAdmin();
        $hr = $this->platform->appoint($super, $hrUser = $this->user('HR'), PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'M3-A test');
        $this->platform->grant($super, $hr, PlatformPermission::COMPANIES_VIEW, 'M3-A test');
        $this->platform->setStatus($super, $hr, PlatformAdministrator::STATUS_INACTIVE, 'M3-A test');
        $this->assertSame([], $this->platform->permissions($hrUser), 'Inactive administrators hold nothing even with grants on record.');

        $this->platform->setStatus($super, PlatformAdministrator::query()->where('user_id', $second->id)->sole(), PlatformAdministrator::STATUS_INACTIVE, 'M3-A test');
        $this->assertSame([], $this->platform->permissions($second));
    }

    public function test_only_an_active_super_admin_appoints_grants_or_changes_status_and_nobody_grants_to_themselves(): void
    {
        $super = $this->superAdmin();
        $admin = $this->platform->appoint($super, $adminUser = $this->user('Platform Admin'), PlatformPermission::TIER_PLATFORM_ADMIN, 'M3-A test');
        foreach (PlatformPermission::DELEGABLE[PlatformPermission::TIER_PLATFORM_ADMIN] as $key) {
            $this->platform->grant($super, $admin, $key, 'M3-A test');
        }
        $hrManager = $this->member($this->company());
        $before = [PlatformAdministrator::query()->count(), DB::table('platform_permission_grants')->count(), PlatformAuditEvent::query()->count()];

        // A fully delegated Platform Admin still cannot manage administrators or escalate itself.
        $this->assertRefused(fn () => $this->platform->appoint($adminUser, $this->user(), PlatformPermission::TIER_SUPER_ADMIN, 'escalate'), PlatformAuthorizationException::class);
        $this->assertRefused(fn () => $this->platform->appoint($adminUser, $this->user(), PlatformPermission::TIER_PLATFORM_ADMIN, 'escalate'), PlatformAuthorizationException::class);
        $this->assertRefused(fn () => $this->platform->grant($adminUser, $admin, PlatformPermission::ADMINS_MANAGE, 'escalate'), PlatformAuthorizationException::class);
        $this->assertRefused(fn () => $this->platform->setStatus($adminUser, PlatformAdministrator::query()->where('user_id', $super->id)->sole(), 'inactive', 'escalate'), PlatformAuthorizationException::class);
        // Company HR authority confers no platform authority.
        $this->assertRefused(fn () => $this->platform->appoint($hrManager, $hrManager, PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'escalate'), PlatformAuthorizationException::class);
        // A Super Admin cannot grant to itself.
        $this->assertRefused(fn () => $this->platform->grant($super, PlatformAdministrator::query()->where('user_id', $super->id)->sole(), PlatformPermission::COMPANIES_VIEW, 'self'));
        // A reason is always required.
        $this->assertRefused(fn () => $this->platform->appoint($super, $this->user(), PlatformPermission::TIER_PLATFORM_ADMIN, '   '));

        $this->assertSame($before, [PlatformAdministrator::query()->count(), DB::table('platform_permission_grants')->count(), PlatformAuditEvent::query()->count()]);
    }

    public function test_super_admin_only_keys_are_never_delegated_and_tier_limits_hold_in_service_and_database(): void
    {
        $super = $this->superAdmin();
        $admin = $this->platform->appoint($super, $this->user('Platform Admin'), PlatformPermission::TIER_PLATFORM_ADMIN, 'M3-A test');
        $hr = $this->platform->appoint($super, $this->user('HR'), PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'M3-A test');
        $superRecord = PlatformAdministrator::query()->where('user_id', $super->id)->sole();

        foreach (PlatformPermission::SUPER_ADMIN_ONLY as $key) {
            $this->assertRefused(fn () => $this->platform->grant($super, $admin, $key, 'M3-A test'));
            $this->assertDatabaseRefuses(fn () => DB::table('platform_permission_grants')->insert(['platform_administrator_id' => $admin->id, 'permission_key' => $key]), 'platform_permission_grants_key_chk');
        }
        foreach ([PlatformPermission::COMPANIES_ONBOARD, PlatformPermission::COMPANIES_ACTIVATE, PlatformPermission::CONFIG_MANAGE] as $key) {
            $this->assertRefused(fn () => $this->platform->grant($super, $hr, $key, 'M3-A test'));
            $this->assertDatabaseRefuses(fn () => DB::table('platform_permission_grants')->insert(['platform_administrator_id' => $hr->id, 'permission_key' => $key]), 'cannot be granted to a Platform HR Admin');
        }
        $this->assertDatabaseRefuses(fn () => DB::table('platform_permission_grants')->insert(['platform_administrator_id' => $superRecord->id, 'permission_key' => PlatformPermission::COMPANIES_VIEW]), 'Super Admins hold every platform permission');
        $this->assertDatabaseRefuses(fn () => DB::table('platform_administrators')->where('id', $admin->id)->update(['tier' => PlatformPermission::TIER_SUPER_ADMIN]), 'cannot be changed');
        $this->assertDatabaseRefuses(fn () => DB::table('platform_administrators')->insert(['id' => (string) Str::ulid(), 'user_id' => $this->user()->id, 'tier' => 'owner', 'status' => 'active']), 'platform_administrators_tier_chk');

        $this->platform->grant($super, $hr, PlatformPermission::COMPANIES_VIEW, 'M3-A test');
        $this->assertDatabaseRefuses(fn () => DB::table('platform_permission_grants')->where('platform_administrator_id', $hr->id)->update(['permission_key' => PlatformPermission::CONFIG_MANAGE]), 'not updated');
        $this->assertSame(0, DB::table('platform_permission_grants')->where('platform_administrator_id', $admin->id)->count());
    }

    public function test_the_last_active_super_admin_cannot_be_deactivated_or_removed(): void
    {
        $super = $this->superAdmin();
        $record = PlatformAdministrator::query()->where('user_id', $super->id)->sole();

        $this->assertRefused(fn () => $this->platform->setStatus($super, $record, PlatformAdministrator::STATUS_INACTIVE, 'M3-A test'));
        $this->assertDatabaseRefuses(fn () => DB::table('platform_administrators')->where('id', $record->id)->update(['status' => 'inactive']), 'last active Super Admin');
        $this->assertDatabaseRefuses(fn () => DB::table('platform_administrators')->where('id', $record->id)->delete(), 'never deleted');
        $this->assertDatabaseRefuses(fn () => DB::statement('TRUNCATE platform_administrators CASCADE'), 'never deleted');
        $this->assertSame('active', $record->fresh()->status);

        // With a second active Super Admin, one may be deactivated; the remaining one is protected again.
        $second = $this->platform->appoint($super, $secondUser = $this->user('Second Super Admin'), PlatformPermission::TIER_SUPER_ADMIN, 'M3-A test');
        $this->platform->setStatus($secondUser, $record, PlatformAdministrator::STATUS_INACTIVE, 'M3-A test');
        $this->assertSame('inactive', $record->fresh()->status);
        $this->assertRefused(fn () => $this->platform->setStatus($secondUser, $second, PlatformAdministrator::STATUS_INACTIVE, 'M3-A test'));
        $this->assertSame([], $this->platform->permissions($super));
    }

    public function test_platform_audit_events_are_append_only(): void
    {
        $super = $this->superAdmin();
        $this->platform->appoint($super, $this->user(), PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'M3-A audit test');
        $event = PlatformAuditEvent::query()->where('reason', 'M3-A audit test')->sole();
        $this->assertSame((string) $super->id, $event->acting_user_id);
        $this->assertSame('web', $event->source);

        $this->assertDatabaseRefuses(fn () => DB::table('platform_audit_events')->where('id', $event->id)->update(['reason' => 'changed']), 'append-only');
        $this->assertDatabaseRefuses(fn () => DB::table('platform_audit_events')->where('id', $event->id)->delete(), 'append-only');
        $this->assertDatabaseRefuses(fn () => DB::statement('TRUNCATE platform_audit_events'), 'append-only');
        $this->assertSame('M3-A audit test', $event->fresh()->reason);
    }

    public function test_platform_rank_grants_no_company_access(): void
    {
        $company = $this->company();
        $super = $this->superAdmin();
        $this->actingAs($super);

        $this->getJson('/api/company/context')->assertForbidden();
        $this->getJson('/api/employees')->assertForbidden();
        // M3-B: without a membership the company page returns the platform user to the platform workspace.
        $this->get('/company')->assertRedirect('/platform');
        $this->from('/company')->post('/company', ['company_id' => $company->id])->assertSessionHasErrors('company_id');
        $this->assertNull(session(CompanyContext::SESSION_KEY));
        $this->withSession([CompanyContext::SESSION_KEY => $company->id])->getJson('/api/employees')->assertForbidden();

        // Only an explicit company membership opens that company, with exactly the membership's rights (D2).
        $this->member($company, $super);
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJson(['company_id' => $company->id]);
        $this->getJson('/api/attendance/setup')->assertForbidden();
    }

    public function test_suspension_blocks_new_and_existing_company_sessions_and_keeps_all_data(): void
    {
        $company = $this->company('Synthetic Suspended');
        $other = $this->company('Synthetic Neighbour');
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SUS-1', 'display_name' => 'Synthetic Suspended Employee']);
        $user = $this->member($company);
        $this->member($other, $user);
        $super = $this->superAdmin();
        $admin = $this->platform->appoint($super, $adminUser = $this->user('Platform Admin'), PlatformPermission::TIER_PLATFORM_ADMIN, 'M3-A test');
        $this->platform->grant($super, $admin, PlatformPermission::COMPANIES_ACTIVATE, 'M3-A test');

        // An existing session with the company selected.
        $this->actingAs($user)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/employees')->assertOk()->assertSee('SUS-1');

        // Suspension is Super Admin only.
        $this->assertRefused(fn () => $this->platform->setCompanyStatus($adminUser, $company, Company::STATUS_SUSPENDED, 'M3-A test'), PlatformAuthorizationException::class);
        $this->platform->setCompanyStatus($super, $company, Company::STATUS_SUSPENDED, 'M3-A test');

        // The same session loses the company on its next request; it is no longer listed or selectable.
        $this->actingAs($user)->getJson('/api/employees')->assertForbidden();
        $this->assertNull(session(CompanyContext::SESSION_KEY));
        $this->getJson('/api/company/context')->assertForbidden();
        $this->get('/company')->assertOk()->assertDontSee($company->company_name)->assertSee($other->company_name);
        $this->from('/company')->post('/company', ['company_id' => $company->id])->assertSessionHasErrors('company_id');
        // The neighbouring company is unaffected.
        $this->post('/company', ['company_id' => $other->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJson(['company_id' => $other->id]);

        // All data is kept.
        $this->assertSame(Company::STATUS_SUSPENDED, $company->fresh()->status);
        $this->assertSame('Synthetic Suspended Employee', $employee->fresh()->display_name);
        $this->assertSame('active', CompanyMembership::query()->where('company_id', $company->id)->where('user_id', $user->id)->sole()->status);

        // Reactivation (delegated platform.companies.activate) restores access.
        $this->platform->setCompanyStatus($adminUser, $company, Company::STATUS_ACTIVE, 'M3-A test');
        $this->actingAs($user)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/employees')->assertOk()->assertSee('SUS-1');

        $this->assertSame(2, PlatformAuditEvent::query()->where('subject_kind', PlatformAuditEvent::SUBJECT_COMPANY)->where('subject_id', $company->id)->count());
        // Withdrawn companies are not changed by this operation.
        $withdrawn = Company::query()->create(['company_name' => 'Synthetic Withdrawn '.Str::ulid(), 'status' => Company::STATUS_WITHDRAWN]);
        $this->assertRefused(fn () => $this->platform->setCompanyStatus($super, $withdrawn, Company::STATUS_SUSPENDED, 'M3-A test'));
        $this->assertSame(Company::STATUS_WITHDRAWN, $withdrawn->fresh()->status);
    }

    public function test_platform_route_middleware_checks_every_request(): void
    {
        Route::middleware(['web', RequirePlatformPermission::class.':'.PlatformPermission::COMPANIES_VIEW])->get('/_m3a-test/platform', fn () => response()->json(['ok' => true]));
        $super = $this->superAdmin();
        $hr = $this->platform->appoint($super, $hrUser = $this->user('HR'), PlatformPermission::TIER_PLATFORM_HR_ADMIN, 'M3-A test');
        $companyUser = $this->member($this->company());

        $this->getJson('/_m3a-test/platform')->assertUnauthorized();
        $this->actingAs($companyUser)->getJson('/_m3a-test/platform')->assertForbidden();
        $this->actingAs($hrUser)->getJson('/_m3a-test/platform')->assertForbidden();
        $this->platform->grant($super, $hr, PlatformPermission::COMPANIES_VIEW, 'M3-A test');
        $this->actingAs($hrUser)->getJson('/_m3a-test/platform')->assertOk();
        $this->actingAs($super)->getJson('/_m3a-test/platform')->assertOk();
        // Revocation applies to the existing session immediately.
        $this->platform->revoke($super, $hr, PlatformPermission::COMPANIES_VIEW, 'M3-A test');
        $this->actingAs($hrUser)->getJson('/_m3a-test/platform')->assertForbidden();
    }

    public function test_bootstrap_command_appoints_only_the_first_super_admin_and_is_guarded(): void
    {
        $user = $this->user('Bootstrap');
        $command = 'hrms:platform-bootstrap-super-admin';
        $valid = ['--email' => strtoupper($user->email), '--reason' => 'M3-A bootstrap test', '--database' => 'proedge_new_hrms_test'];
        $counts = fn (): array => [User::query()->count(), CompanyMembership::query()->count(), AttendancePayrollActionGrant::query()->count()];
        $before = $counts();

        $this->artisan($command, $valid)->expectsOutputToContain('APP_ENV is local')->assertFailed();
        $this->app['env'] = 'local';
        try {
            foreach ([
                [['--database' => null] + $valid, 'Confirm the connected database'],
                [['--database' => 'proedge_new_hrms_uat'] + $valid, 'Confirm the connected database'],
                [['--database' => 'proedge_new_hrms'] + $valid, 'Confirm the connected database'],
                [['--reason' => '  '] + $valid, 'reason'],
                [['--email' => 'nobody-'.Str::ulid().'@example.test'] + $valid, 'never creates users'],
            ] as [$options, $message]) {
                $this->artisan($command, $options)->expectsOutputToContain($message)->assertFailed();
            }
            $this->assertSame(0, PlatformAdministrator::query()->where('tier', 'super_admin')->where('status', 'active')->count(), 'The test database starts without an active Super Admin.');

            $this->artisan($command, $valid)->expectsOutputToContain('First Super Admin appointed')->assertSuccessful();
            $record = PlatformAdministrator::query()->where('user_id', $user->id)->sole();
            $this->assertSame([PlatformPermission::TIER_SUPER_ADMIN, 'active', null], [$record->tier, $record->status, $record->appointed_by_user_id]);
            $event = PlatformAuditEvent::query()->where('subject_id', $record->id)->sole();
            $this->assertSame([PlatformAuditEvent::ACTION_SUPER_ADMIN_BOOTSTRAPPED, 'console', null, 'M3-A bootstrap test'], [$event->action_kind, $event->source, $event->acting_user_id, $event->reason]);
            $this->assertSame('unauthenticated_console', $event->new_value['console']['operator_identity']);

            // Never a second time from the console.
            $this->artisan($command, ['--email' => $this->user('Second')->email] + $valid)->expectsOutputToContain('already exists')->assertFailed();
            $this->assertSame(1, PlatformAdministrator::query()->count());
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame([$before[0] + 1, $before[1], $before[2]], $counts(), 'Only the second test fixture user was added; no membership or company grant.');
    }
}
