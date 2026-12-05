<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\User;
use App\Platform\PlatformAuthority;
use App\Platform\PlatformPermission;
use App\Uat\UatQuickLogin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * M3-B: platform login and read-only platform workspace on proedge_new_hrms_test.
 * Platform users go straight to /platform, never get company access without an explicit
 * membership (D-PLAT-02), and every workspace section follows current platform permissions.
 * Every write is rolled back.
 */
class PlatformWorkspaceTest extends EmployeeDatabaseTestCase
{
    private const PASSWORD = 'synthetic-passphrase-1';

    private PlatformAuthority $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
        $this->platform = app(PlatformAuthority::class);
    }

    private function user(string $label, ?string $email = null): User
    {
        return User::query()->create([
            'name' => 'Synthetic '.$label,
            'email' => $email ?? 'workspace-'.strtolower((string) Str::ulid()).'@example.test',
            'password' => self::PASSWORD,
        ]);
    }

    private function superAdmin(?string $email = null): User
    {
        $user = $this->user('Super Admin', $email);
        PlatformAdministrator::query()->create(['user_id' => $user->id, 'tier' => PlatformPermission::TIER_SUPER_ADMIN, 'status' => 'active']);

        return $user;
    }

    /** @param list<string> $grants */
    private function appointed(User $super, string $tier, array $grants, ?string $email = null): User
    {
        $user = $this->user($tier, $email);
        $administrator = $this->platform->appoint($super, $user, $tier, 'Synthetic M3-B test appointment');
        foreach ($grants as $grant) {
            $this->platform->grant($super, $administrator, $grant, 'Synthetic M3-B test grant');
        }

        return $user;
    }

    private function company(string $status = Company::STATUS_ACTIVE): Company
    {
        return Company::query()->create(['company_name' => 'Synthetic Workspace Co '.strtolower((string) Str::ulid()), 'status' => $status]);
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

    public function test_platform_users_sign_in_to_the_platform_workspace_without_company_access(): void
    {
        $super = $this->superAdmin();
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW, PlatformPermission::AUDIT_READ]);
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [PlatformPermission::COMPANIES_VIEW]);

        foreach ([$super, $admin, $hr] as $user) {
            $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect('/platform');
            $this->assertAuthenticatedAs($user);
            // No company selection page: the platform user is sent back to the platform workspace.
            $this->get('/company')->assertRedirect('/platform');
            // Company isolation is unchanged: no company context, no employees, no company selection.
            $this->getJson('/api/company/context')->assertStatus(403);
            $this->getJson('/api/employees')->assertStatus(403);
            $this->post('/company', ['company_id' => $this->company()->id])->assertSessionHasErrors();
            $this->getJson('/api/company/context')->assertStatus(403);
            $this->getJson('/api/platform/me')->assertOk()->assertJsonPath('has_company_access', false);
            $this->post('/logout')->assertRedirect(route('login'));
            $this->getJson('/api/platform/me')->assertStatus(401);
        }
    }

    public function test_a_remembered_platform_deep_link_is_kept_and_company_links_are_not(): void
    {
        $super = $this->superAdmin();

        $this->withSession(['url.intended' => url('/platform/companies')])
            ->post('/login', ['email' => $super->email, 'password' => self::PASSWORD])
            ->assertRedirect(url('/platform/companies'));
        $this->post('/logout');

        $this->withSession(['url.intended' => url('/session/employees')])
            ->post('/login', ['email' => $super->email, 'password' => self::PASSWORD])
            ->assertRedirect('/platform');
    }

    public function test_company_users_keep_company_selection_and_cannot_use_the_platform_api(): void
    {
        $company = $this->company();
        $user = $this->member($company);

        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertRedirect('/company');
        $this->get('/company')->assertOk()->assertSee($company->company_name);
        foreach (['/api/platform/me', '/api/platform/dashboard', '/api/platform/companies'] as $path) {
            $this->getJson($path)->assertStatus(403);
        }
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJsonPath('company_id', (string) $company->id);
        $this->getJson('/api/platform/companies')->assertStatus(403);
    }

    public function test_the_platform_api_requires_authentication(): void
    {
        foreach (['/api/platform/me', '/api/platform/dashboard', '/api/platform/companies'] as $path) {
            $this->getJson($path)->assertStatus(401);
        }
    }

    public function test_dashboard_sections_follow_permissions_and_use_real_figures(): void
    {
        $super = $this->superAdmin();
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW, PlatformPermission::AUDIT_READ]);
        $bare = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, []);
        $this->company(Company::STATUS_SUSPENDED);

        $expected = [
            'total' => Company::query()->count(),
            'pending' => Company::query()->where('status', 'Pending')->count(),
            'active' => Company::query()->where('status', 'Active')->count(),
            'suspended' => Company::query()->where('status', 'Suspended')->count(),
            'withdrawn' => Company::query()->where('status', 'withdrawn')->count(),
            'employees' => DB::table('employees')->count(),
            'active_memberships' => DB::table('company_memberships')->where('status', 'active')->count(),
        ];
        $this->assertGreaterThanOrEqual(1, $expected['suspended']);

        $this->actingAs($super);
        $this->getJson('/api/platform/me')->assertOk()
            ->assertJsonPath('tier', PlatformPermission::TIER_SUPER_ADMIN)
            ->assertJsonPath('tier_label', 'Super Admin')
            ->assertJsonPath('permissions', PlatformPermission::ALL);
        $dashboard = $this->getJson('/api/platform/dashboard')->assertOk()
            ->assertJsonPath('companies', $expected)
            ->assertJsonStructure(['administrators' => [['tier', 'label', 'active']], 'recent_audit' => [['id', 'action_kind', 'subject_kind', 'source', 'acted_at']]]);
        $tiers = collect($dashboard->json('administrators'))->pluck('active', 'tier');
        foreach (PlatformPermission::TIERS as $tier) {
            $this->assertSame(PlatformAdministrator::query()->where('tier', $tier)->where('status', 'active')->count(), $tiers[$tier]);
        }
        // The audit preview carries no values or reasons.
        $this->assertArrayNotHasKey('reason', $dashboard->json('recent_audit.0'));
        $this->assertArrayNotHasKey('new_value', $dashboard->json('recent_audit.0'));

        $this->actingAs($hr);
        $this->getJson('/api/platform/me')->assertOk()
            ->assertJsonPath('tier_label', 'Platform HR Admin')
            ->assertJsonPath('permissions', [PlatformPermission::COMPANIES_VIEW, PlatformPermission::AUDIT_READ]);
        $this->getJson('/api/platform/dashboard')->assertOk()
            ->assertJsonPath('companies', $expected)
            ->assertJsonMissingPath('administrators')
            ->assertJsonStructure(['recent_audit']);

        $this->actingAs($bare);
        $this->getJson('/api/platform/dashboard')->assertOk()
            ->assertJsonMissingPath('companies')
            ->assertJsonMissingPath('administrators')
            ->assertJsonMissingPath('recent_audit');
        $this->getJson('/api/platform/companies')->assertStatus(403);
    }

    public function test_company_directory_is_read_only_and_matches_the_database(): void
    {
        $super = $this->superAdmin();
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW]);
        $suspended = $this->company(Company::STATUS_SUSPENDED);
        $this->member($suspended);
        $this->member($suspended, $this->user('Second'));

        $this->actingAs($hr);
        $response = $this->getJson('/api/platform/companies')->assertOk();
        $rows = collect($response->json('companies'));
        $this->assertSame(Company::query()->count(), $rows->count());
        $row = $rows->firstWhere('id', (string) $suspended->id);
        $this->assertSame(['id', 'name', 'code', 'status', 'employees', 'active_memberships', 'created_at'], array_keys($row));
        $this->assertSame('Suspended', $row['status']);
        $this->assertSame(2, $row['active_memberships']);
        $this->assertSame(0, $row['employees']);

        // Read-only: no write route exists for the directory.
        // M3-C: the directory itself stays read-only; onboarding is a separate, permission-gated route.
        $this->postJson('/api/platform/companies', [])->assertForbidden();
    }

    public function test_deactivation_and_revocation_apply_to_existing_sessions(): void
    {
        $super = $this->superAdmin();
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW]);
        $administrator = $this->platform->administrator($hr);

        $this->actingAs($hr);
        $this->getJson('/api/platform/companies')->assertOk();
        $this->platform->revoke($super, $administrator, PlatformPermission::COMPANIES_VIEW, 'Synthetic M3-B revocation');
        $this->getJson('/api/platform/companies')->assertStatus(403);
        $this->getJson('/api/platform/me')->assertOk()->assertJsonPath('permissions', []);

        $this->platform->setStatus($super, $administrator, PlatformAdministrator::STATUS_INACTIVE, 'Synthetic M3-B deactivation');
        $this->getJson('/api/platform/me')->assertStatus(403);
        $this->getJson('/api/platform/dashboard')->assertStatus(403);
    }

    public function test_a_platform_user_with_an_explicit_membership_keeps_normal_company_access(): void
    {
        $super = $this->superAdmin();
        $company = $this->company();
        $this->member($company, $super);

        $this->post('/login', ['email' => $super->email, 'password' => self::PASSWORD])->assertRedirect('/platform');
        $this->getJson('/api/platform/me')->assertOk()->assertJsonPath('has_company_access', true);
        // Company access still goes through the normal selection (no automatic company).
        $this->getJson('/api/company/context')->assertStatus(403);
        $this->get('/company')->assertOk()->assertSee($company->company_name);
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJsonPath('company_id', (string) $company->id);
        // A company the platform user is not a member of stays refused.
        $this->post('/company', ['company_id' => $this->company()->id])->assertSessionHasErrors();
        $this->getJson('/api/company/context')->assertOk()->assertJsonPath('company_id', (string) $company->id);
    }

    public function test_platform_quick_login_personas_are_exact_and_fail_closed(): void
    {
        foreach (['platform-super@example.test', 'platform-admin@example.test'] as $email) {
            if (User::query()->where('email', $email)->exists()) {
                $this->markTestSkipped('Fixed platform persona email already present in the test database.');
            }
        }
        $quick = app(UatQuickLogin::class);
        $eligible = fn (string $persona) => (new \ReflectionMethod($quick, 'eligible'))->invoke($quick, $persona);

        $this->assertTrue(UatQuickLogin::isPlatformPersona(UatQuickLogin::SUPER_ADMIN));
        $this->assertTrue(UatQuickLogin::isPlatformPersona(UatQuickLogin::PLATFORM_ADMIN));
        $this->assertFalse(UatQuickLogin::isPlatformPersona(UatQuickLogin::DEMO_HR_ADMIN));
        $this->assertNull($eligible(UatQuickLogin::SUPER_ADMIN));

        $super = $this->superAdmin('platform-super@example.test');
        $account = $eligible(UatQuickLogin::SUPER_ADMIN);
        $this->assertSame((string) $super->id, (string) $account['user']->id);
        $this->assertSame([], $account['companies']);
        $this->assertSame(PlatformPermission::TIER_SUPER_ADMIN, $account['platform_administrator']->tier);

        $this->assertNull($eligible(UatQuickLogin::PLATFORM_ADMIN));
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [
            PlatformPermission::COMPANIES_VIEW, PlatformPermission::COMPANIES_ONBOARD, PlatformPermission::COMPANIES_ACTIVATE,
        ], 'platform-admin@example.test');
        $this->assertNull($eligible(UatQuickLogin::PLATFORM_ADMIN), 'Missing grant must fail closed.');
        $administrator = $this->platform->administrator($admin);
        $this->platform->grant($super, $administrator, PlatformPermission::AUDIT_READ, 'Synthetic M3-B grant');
        $this->assertNotNull($eligible(UatQuickLogin::PLATFORM_ADMIN));
        $this->platform->grant($super, $administrator, PlatformPermission::CONFIG_MANAGE, 'Synthetic M3-B extra grant');
        $this->assertNull($eligible(UatQuickLogin::PLATFORM_ADMIN), 'Extra grant must fail closed.');

        // Any company membership disqualifies a platform persona.
        $this->member($this->company(), $super);
        $this->assertNull($eligible(UatQuickLogin::SUPER_ADMIN));
    }

    public function test_platform_quick_login_audit_action_is_registered(): void
    {
        $this->assertSame('platform_uat_quick_login', PlatformAuditEvent::ACTION_UAT_QUICK_LOGIN);
        $this->assertSame(['email' => 'platform-super@example.test', 'company_ids' => []], app(UatQuickLogin::class)->personaDefinition(UatQuickLogin::SUPER_ADMIN));
        $this->assertSame(['email' => 'platform-admin@example.test', 'company_ids' => []], app(UatQuickLogin::class)->personaDefinition(UatQuickLogin::PLATFORM_ADMIN));
    }
}
