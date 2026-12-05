<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Tenancy\CompanyContext;
use App\Uat\UatDemoLogin;
use App\Uat\UatProvisioner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * UAT-LOGIN-01A: the local test-database-only demo sign-in. Fixtures are
 * UAT-style companies and users created inside the test transaction; the
 * persistent Phase 1 UAT accounts are only read.
 */
class UatDemoLoginTest extends EmployeeDatabaseTestCase
{
    private const PROTECTED_APPROVER = '01M7G7JRFMZEVSRZG7G4AR136Z';

    private const PRO_EDGE = '01M4KG2364VXPYVZCM7HZTGPB1';

    protected function tearDown(): void
    {
        foreach ([UatDemoLogin::FLAG, UatDemoLogin::TEST_SERVER_FLAG] as $flag) {
            unset($_ENV[$flag], $_SERVER[$flag]);
            putenv($flag);
        }
        parent::tearDown();
    }

    public function test_the_gate_needs_every_condition_and_a_closed_gate_answers_404(): void
    {
        $company = $this->uatCompany('Gate');
        $user = $this->uatUser('gate', $company);
        $demo = app(UatDemoLogin::class);

        $this->assertFalse($demo->enabled(), 'Closed by default.');
        $this->postJson('/uat-demo-login', ['user_id' => $user->id, 'company_id' => $company->id])->assertNotFound();
        $this->assertGuest();

        $this->openGate();
        $this->assertTrue($demo->enabled());

        $this->app['env'] = 'production';
        $this->assertFalse($demo->enabled(), 'APP_ENV must be local or testing.');
        $this->app['env'] = 'testing';

        config(['uat.demo_login' => false]);
        $this->assertFalse($demo->enabled(), 'The configuration entry must be enabled.');
        config(['uat.demo_login' => true]);

        $this->setFlag(UatDemoLogin::FLAG, null);
        $this->assertFalse($demo->enabled(), 'The process flag must be set.');
        $this->setFlag(UatDemoLogin::FLAG, '1');

        $this->setFlag(UatDemoLogin::TEST_SERVER_FLAG, null);
        $this->assertFalse($demo->enabled(), 'The test-server flag must be set.');
        $this->setFlag(UatDemoLogin::TEST_SERVER_FLAG, '1');

        config(['database.connections.uat_demo_probe' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('uat_demo_probe');
        $this->assertFalse($demo->enabled(), 'The live connection must be the local PostgreSQL test database.');
        DB::setDefaultConnection('pgsql');
        DB::purge('uat_demo_probe');

        $this->assertTrue($demo->enabled());
        $this->assertFalse(AuditEvent::query()->where('action_kind', AuditEvent::ACTION_UAT_DEMO_LOGIN)->where('subject_id', $user->id)->exists(), 'A closed gate never signs in or audits.');
    }

    public function test_an_eligible_account_signs_in_with_a_new_session_its_company_and_an_audit_event(): void
    {
        $company = $this->uatCompany('Valid');
        $hr = $this->uatUser('hr', $company, ['attendance:manage_attendance_setup', 'attendance:manage_roster'], manageEmployees: true);
        $this->openGate();
        $this->withSession(['probe' => 'before sign-in']);
        $before = $this->app['session.store']->getId();

        $this->post('/uat-demo-login', ['user_id' => $hr->id, 'company_id' => $company->id])
            ->assertRedirect('/session/attendance/setup');

        $this->assertAuthenticatedAs($hr);
        $this->assertNotSame($before, $this->app['session.store']->getId(), 'The session id must be regenerated.');
        $this->assertSame($company->id, $this->app['session.store']->get(CompanyContext::SESSION_KEY));
        $audit = AuditEvent::query()->where('action_kind', AuditEvent::ACTION_UAT_DEMO_LOGIN)->where('subject_id', $hr->id)->firstOrFail();
        $this->assertSame([$company->id, $hr->id], [$audit->company_id, $audit->acting_user_id]);
        $this->assertSame('/session/attendance/setup', $audit->new_value['workspace']);
        // A company-scoped endpoint resolves the stored company (GET /api/company/context is not used:
        // it is registered outside RequireCompanyContext and cannot resolve its context; reported separately).
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('company_name', $company->company_name);
    }

    public function test_the_route_is_registered_only_for_a_flagged_local_server_or_unit_tests(): void
    {
        $this->assertTrue(UatDemoLogin::registersRoute(), 'Unit tests register the route; the controller still applies the full gate.');
        $this->assertTrue(app('router')->has('uat-demo-login.store'));
    }

    public function test_an_employee_account_lands_on_its_own_roster(): void
    {
        $company = $this->uatCompany('Employee');
        $employee = $this->uatUser('employee', $company);
        $this->openGate();

        $this->post('/uat-demo-login', ['user_id' => $employee->id, 'company_id' => $company->id])->assertRedirect('/session/my-roster');
        $this->assertAuthenticatedAs($employee);
    }

    public function test_wrong_companies_and_ineligible_or_protected_accounts_are_refused_without_signing_in(): void
    {
        $company = $this->uatCompany('Allowed');
        $other = $this->uatCompany('Other');
        $inactiveCompany = $this->uatCompany('Withdrawn', 'withdrawn');
        $hr = $this->uatUser('hr2', $company, ['attendance:manage_attendance_setup']);
        $inactiveMember = $this->uatUser('inactive', $company, status: 'inactive');
        $wrongEmail = $this->member('clerk-'.Str::lower(Str::random(6)).'@example.test', $company);
        $mixed = $this->uatUser('mixed', $company);
        CompanyMembership::query()->create(['user_id' => $mixed->id, 'company_id' => self::PRO_EDGE, 'status' => 'active', 'can_manage_employees' => false]);
        $inInactive = $this->uatUser('closed', $inactiveCompany);
        $this->openGate();

        $refusals = [
            [$hr->id, $other->id],
            [$inactiveMember->id, $company->id],
            [$wrongEmail->id, $company->id],
            [$mixed->id, $company->id],
            [$inInactive->id, $inactiveCompany->id],
            [self::PROTECTED_APPROVER, self::PRO_EDGE],
            [self::PROTECTED_APPROVER, $company->id],
            [strtoupper((string) Str::ulid()), $company->id],
        ];
        foreach ($refusals as [$userId, $companyId]) {
            // The 5-per-minute limit is covered by its own test; reset it so every refusal is checked.
            Cache::flush();
            $this->postJson('/uat-demo-login', ['user_id' => $userId, 'company_id' => $companyId])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['user_id']);
            $this->assertGuest();
        }
        Cache::flush();
        $this->postJson('/uat-demo-login', ['user_id' => $hr->id, 'company_id' => $company->id, 'email' => 'uat.hr@example.test'])->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson('/uat-demo-login', ['email' => $hr->email, 'company_id' => $company->id])->assertUnprocessable();
        $this->assertGuest();
        $this->assertFalse(AuditEvent::query()->where('action_kind', AuditEvent::ACTION_UAT_DEMO_LOGIN)->whereIn('company_id', [$company->id, $other->id, $inactiveCompany->id, self::PRO_EDGE])->exists());
    }

    public function test_the_account_list_shows_only_eligible_accounts_and_no_credentials(): void
    {
        $company = $this->uatCompany('Listing');
        $hr = $this->uatUser('listing-hr', $company, ['attendance:manage_attendance_setup', 'leave_position_writer'], manageEmployees: true);
        $employee = $this->uatUser('listing-employee', $company);
        $mixed = $this->uatUser('listing-mixed', $company);
        CompanyMembership::query()->create(['user_id' => $mixed->id, 'company_id' => self::PRO_EDGE, 'status' => 'active', 'can_manage_employees' => false]);

        $groups = collect(app(UatDemoLogin::class)->accounts());
        $group = $groups->firstWhere('company_id', $company->id);
        $accounts = collect($group['accounts'])->keyBy('user_id');

        $this->assertEqualsCanonicalizing([$employee->id, $hr->id], $accounts->keys()->all());
        $this->assertFalse($accounts->has($mixed->id), 'An account with a non-UAT membership is never listed.');
        $this->assertSame('Employees, Attendance Setup, Leave positions', $accounts[$hr->id]['role']);
        $this->assertSame('Employee access only (no HR permissions)', $accounts[$employee->id]['role']);
        $this->assertSame(['user_id', 'name', 'email', 'role', 'workspace'], array_keys($accounts[$hr->id]));
        $this->assertStringNotContainsStringIgnoringCase('password', (string) json_encode($groups->all()));
        $this->assertFalse($groups->contains(fn (array $row): bool => $row['company_id'] === self::PRO_EDGE), 'Non-UAT companies are never listed.');
    }

    public function test_a_demo_session_stays_in_its_company(): void
    {
        $company = $this->uatCompany('Isolation A');
        $other = $this->uatCompany('Isolation B');
        $outsider = $this->uatUser('outsider', $other, ['attendance:manage_attendance_setup']);
        $this->uatUser('insider', $company, ['attendance:manage_attendance_setup']);
        $this->openGate();

        $this->post('/uat-demo-login', ['user_id' => $outsider->id, 'company_id' => $other->id])->assertRedirect('/session/attendance/setup');
        $this->post('/company', ['company_id' => $company->id])->assertSessionHasErrors();

        $this->assertSame($other->id, $this->app['session.store']->get(CompanyContext::SESSION_KEY));
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('company_name', $other->company_name);
    }

    public function test_csrf_is_required(): void
    {
        $company = $this->uatCompany('Csrf');
        $user = $this->uatUser('csrf', $company);
        $this->openGate();
        $this->app['env'] = 'local';
        try {
            $this->post('/uat-demo-login', ['user_id' => $user->id, 'company_id' => $company->id])->assertStatus(419);
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertGuest();
    }

    public function test_sign_in_attempts_are_rate_limited(): void
    {
        $company = $this->uatCompany('Throttle');
        $this->openGate();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/uat-demo-login', ['user_id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id])->assertUnprocessable();
        }

        $this->postJson('/uat-demo-login', ['user_id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_logout_ends_a_demo_session(): void
    {
        $company = $this->uatCompany('Logout');
        $user = $this->uatUser('logout', $company);
        $this->openGate();
        $this->post('/uat-demo-login', ['user_id' => $user->id, 'company_id' => $company->id]);
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect(route('login'));

        $this->assertGuest();
        $this->getJson('/api/company/context')->assertUnauthorized();
    }

    public function test_normal_password_login_is_unchanged_while_the_gate_is_open(): void
    {
        $company = $this->uatCompany('Normal');
        $user = $this->uatUser('normal', $company);
        $this->openGate();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-passphrase-1'])->assertSessionHasErrors(['email']);
        $this->assertGuest();
        // M2 (D-LOCAL-03): normal sign-in continues to company selection.
        $this->post('/login', ['email' => $user->email, 'password' => 'synthetic-passphrase-1'])->assertRedirect('/company');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_login_page_hides_the_demo_panel_while_the_gate_is_closed(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('id="password"', $html, 'The normal email and password login stays available.');
        $this->assertStringNotContainsString('Local UAT Demo Login', $html);
        $this->assertStringNotContainsString('data-uat-demo-login', $html);
        $this->assertStringNotContainsString('uat-demo-login', $html);
    }

    public function test_the_login_page_shows_server_derived_accounts_without_passwords_when_the_gate_is_open(): void
    {
        $company = $this->uatCompany('Panel');
        $hr = $this->uatUser('panel-hr', $company, ['attendance:manage_attendance_setup'], manageEmployees: true);
        $employee = $this->uatUser('panel-employee', $company);
        $mixed = $this->uatUser('panel-mixed', $company);
        CompanyMembership::query()->create(['user_id' => $mixed->id, 'company_id' => self::PRO_EDGE, 'status' => 'active', 'can_manage_employees' => false]);
        $this->openGate();

        $html = $this->get('/login')->assertOk()->getContent();
        $start = strpos($html, 'data-uat-demo-login');
        $this->assertNotFalse($start);
        $panel = substr($html, $start, strpos($html, '</section>', $start) - $start);

        $this->assertStringContainsString('id="password"', $html, 'The normal login form is still rendered.');
        $this->assertStringContainsString('Local UAT Demo Login', $panel);
        $this->assertStringContainsString('action="'.route('uat-demo-login.store').'"', $panel);
        $this->assertStringContainsString('name="_token"', $panel);
        $this->assertStringContainsString('name="company_id"', $panel);
        $this->assertStringContainsString('name="user_id"', $panel);
        $this->assertStringContainsString('<option value="'.$company->id.'"', $panel);
        $this->assertStringContainsString('<option value="'.$hr->id.'" data-company="'.$company->id.'" data-email="'.$hr->email.'" data-role="Employees, Attendance Setup"', $panel);
        $this->assertStringContainsString('<option value="'.$employee->id.'" data-company="'.$company->id.'" data-email="'.$employee->email.'" data-role="Employee access only (no HR permissions)"', $panel);
        $this->assertStringNotContainsString($mixed->id, $panel, 'An account with a non-UAT membership is never offered.');
        $this->assertStringNotContainsString(self::PRO_EDGE, $panel, 'Non-UAT companies are never offered.');
        $this->assertStringContainsString('Log in to Workspace', $panel);
        // The demo panel has no password field and carries no credential (its explanatory text may say "No password is used").
        $this->assertStringNotContainsStringIgnoringCase('type="password"', $panel);
        $this->assertStringNotContainsStringIgnoringCase('name="password"', $panel);
        $this->assertStringNotContainsStringIgnoringCase('autocomplete="current-password"', $panel);
        $this->assertStringNotContainsStringIgnoringCase('autocomplete="new-password"', $panel);
        $this->assertStringNotContainsString('synthetic-passphrase-1', $panel);
        $this->assertSame(1, substr_count($html, 'type="password"'), 'Only the normal login form has a password field.');
    }

    private function openGate(): void
    {
        config(['uat.demo_login' => true]);
        $this->setFlag(UatDemoLogin::FLAG, '1');
        $this->setFlag(UatDemoLogin::TEST_SERVER_FLAG, '1');
    }

    private function setFlag(string $name, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            return;
        }
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }

    private function uatCompany(string $name, string $status = 'Active'): Company
    {
        $company = new Company;
        $company->forceFill([
            'company_code' => 'UAT-T-'.strtoupper(Str::random(8)),
            'company_name' => 'Synthetic UAT '.$name,
            'status' => $status,
            'source_system' => UatProvisioner::SOURCE_SYSTEM,
            'source_key' => UatProvisioner::SOURCE_SYSTEM.':test-'.Str::lower(Str::random(10)),
        ])->save();

        return $company;
    }

    /**
     * @param  list<string>  $grants
     */
    private function uatUser(string $key, Company $company, array $grants = [], bool $manageEmployees = false, string $status = 'active'): User
    {
        $user = $this->member('uat.t-'.$key.'-'.Str::lower(Str::random(6)).'@example.test', $company, $status, $manageEmployees);
        foreach ($grants as $grant) {
            if (str_starts_with($grant, 'attendance:')) {
                AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => substr($grant, 11), 'authorized_at' => now()]);
            } else {
                DB::table($grant.'s')->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
            }
        }

        return $user;
    }

    private function member(string $email, Company $company, string $status = 'active', bool $manageEmployees = false): User
    {
        $user = User::query()->create(['name' => 'Synthetic '.$email, 'email' => $email, 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => $status, 'can_manage_employees' => $manageEmployees]);

        return $user;
    }
}
