<?php

namespace Tests\Feature;

use App\Http\Controllers\PlatformManagementController;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\User;
use App\Platform\PlatformAuthority;
use App\Platform\PlatformPermission;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * M3-C: platform management on proedge_new_hrms_test (D1 Pending lifecycle, D2 Super Admin
 * company access authorization, D3 existing users only). Every write is rolled back.
 */
class PlatformManagementTest extends EmployeeDatabaseTestCase
{
    private PlatformAuthority $platform;

    private const COMPANY_GRANT_TABLES = [
        'attendance_payroll_action_grants', 'punch_recording_writers', 'leave_position_writers', 'leave_request_submitters',
        'leave_approvers', 'leave_cancellation_reviewers', 'leave_balance_confirmers',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
        $this->platform = app(PlatformAuthority::class);
    }

    private function user(string $label = 'User'): User
    {
        return User::query()->create([
            'name' => 'Synthetic '.$label,
            'email' => 'm3c-'.strtolower((string) Str::ulid()).'@example.test',
            'password' => 'synthetic-passphrase-1',
        ]);
    }

    private function superAdmin(): User
    {
        $user = $this->user('Super Admin');
        PlatformAdministrator::query()->create(['user_id' => $user->id, 'tier' => PlatformPermission::TIER_SUPER_ADMIN, 'status' => 'active']);

        return $user;
    }

    /** @param list<string> $grants */
    private function appointed(User $super, string $tier, array $grants = []): User
    {
        $user = $this->user($tier);
        $administrator = $this->platform->appoint($super, $user, $tier, 'Synthetic M3-C appointment');
        foreach ($grants as $grant) {
            $this->platform->grant($super, $administrator, $grant, 'Synthetic M3-C grant');
        }

        return $user;
    }

    private function company(string $status = Company::STATUS_ACTIVE): Company
    {
        return Company::query()->create(['company_name' => 'Synthetic M3-C Co '.strtolower((string) Str::ulid()), 'status' => $status]);
    }

    private function grantRows(User $user): int
    {
        return array_sum(array_map(fn (string $t): int => DB::table($t)->where('user_id', $user->id)->count(), self::COMPANY_GRANT_TABLES));
    }

    public function test_onboarding_creates_a_pending_company_that_allows_no_company_operation_until_activation(): void
    {
        $super = $this->superAdmin();
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [PlatformPermission::COMPANIES_ONBOARD, PlatformPermission::COMPANIES_ACTIVATE]);
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW]);
        $name = 'Synthetic Onboarded '.strtolower((string) Str::ulid());

        $this->actingAs($hr)->postJson('/api/platform/companies', ['company_name' => $name, 'reason' => 'x'])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/platform/companies', ['company_name' => $name, 'company_code' => 'syn-'.substr((string) Str::ulid(), -6)])->assertStatus(422);
        $created = $this->actingAs($admin)->postJson('/api/platform/companies', ['company_name' => $name, 'company_code' => 'syn-m3c', 'reason' => 'Onboard synthetic company'])
            ->assertCreated()->assertJsonPath('status', 'Pending');
        $company = Company::query()->findOrFail($created->json('id'));
        $this->assertSame('SYN-M3C', $company->company_code);
        $this->assertSame(1, PlatformAuditEvent::query()->where('action_kind', PlatformAuditEvent::ACTION_COMPANY_ONBOARDED)->where('subject_id', $company->id)
            ->where('acting_user_id', $admin->id)->where('reason', 'Onboard synthetic company')->count());
        // Duplicate name or code is refused.
        $this->actingAs($admin)->postJson('/api/platform/companies', ['company_name' => strtoupper($name), 'reason' => 'dup'])->assertStatus(422);

        // A member of a Pending company cannot select it or use any company endpoint.
        $member = $this->user('Pending member');
        $this->platform->authorizeMembership($super, $company, $member, true, false, 'Prepare onboarding access');
        $this->actingAs($member);
        $this->post('/company', ['company_id' => $company->id])->assertSessionHasErrors();
        $this->withSession([CompanyContext::SESSION_KEY => $company->id])->getJson('/api/employees')->assertForbidden();
        $this->getJson('/api/company/context')->assertForbidden();

        // Pending cannot be suspended; activation needs companies.activate and opens access.
        $this->actingAs($super)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Suspended', 'reason' => 'x'])->assertStatus(422);
        $this->actingAs($hr)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Active', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($admin)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Active', 'reason' => 'Activate after onboarding'])
            ->assertOk()->assertJsonPath('status', 'Active');
        $this->actingAs($member);
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJsonPath('company_id', (string) $company->id);
    }

    public function test_suspension_is_super_admin_only_blocks_existing_sessions_and_keeps_data(): void
    {
        $super = $this->superAdmin();
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [PlatformPermission::COMPANIES_ACTIVATE]);
        $company = $this->company();
        $member = $this->user('Member');
        $this->platform->authorizeMembership($super, $company, $member, true, false, 'Access');
        $this->actingAs($member)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk();

        $this->actingAs($admin)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Suspended', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($super)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Suspended'])->assertStatus(422);
        $this->actingAs($super)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Suspended', 'reason' => 'Synthetic suspension'])->assertOk();

        $this->actingAs($member)->getJson('/api/company/context')->assertForbidden();
        $this->assertSame(1, CompanyMembership::query()->where('company_id', $company->id)->where('status', 'active')->count());
        $this->actingAs($admin)->postJson("/api/platform/companies/{$company->id}/status", ['status' => 'Active', 'reason' => 'Reactivate'])->assertOk();
        $this->actingAs($member)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
    }

    public function test_company_access_is_super_admin_only_explicit_and_grants_nothing_else(): void
    {
        $super = $this->superAdmin();
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [
            PlatformPermission::COMPANIES_VIEW, PlatformPermission::COMPANIES_ONBOARD, PlatformPermission::COMPANIES_ACTIVATE, PlatformPermission::AUDIT_READ, PlatformPermission::CONFIG_MANAGE,
        ]);
        $company = $this->company();
        $target = $this->user('Target');
        $path = "/api/platform/companies/{$company->id}/memberships";
        $body = ['email' => $target->email, 'can_manage_employees' => true, 'can_manage_organization_masters' => false, 'reason' => 'Authorize synthetic HR'];

        // Not delegable: even a Platform Admin with every delegable key cannot authorize access.
        $this->actingAs($admin)->postJson($path, $body)->assertForbidden();
        $this->actingAs($admin)->getJson($path)->assertForbidden();
        $this->assertSame(0, CompanyMembership::query()->where('user_id', $target->id)->count());
        // Self-authorization is refused, including for a Super Admin.
        $this->actingAs($super)->postJson($path, ['email' => $super->email] + $body)->assertStatus(422);
        // Unknown users are never created.
        $this->actingAs($super)->postJson($path, ['email' => 'nobody-'.Str::ulid().'@example.test'] + $body)->assertStatus(422);

        $before = AuditEvent::query()->where('company_id', $company->id)->count();
        $this->actingAs($super)->postJson($path, $body)->assertOk()->assertJsonPath('status', 'active');
        $membership = CompanyMembership::query()->where('user_id', $target->id)->sole();
        $this->assertTrue($membership->can_manage_employees);
        $this->assertFalse($membership->can_manage_organization_masters);
        $this->assertNull($membership->employee_id);
        $this->assertSame(0, $this->grantRows($target), 'Membership must not grant attendance, leave, payroll, punch or approval permissions.');
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_MEMBERSHIP_PROVISIONED)->where('subject_id', $membership->id)->count());
        $this->assertSame($before + 1, AuditEvent::query()->where('company_id', $company->id)->count());
        $this->assertSame(1, PlatformAuditEvent::query()->where('action_kind', PlatformAuditEvent::ACTION_MEMBERSHIP_AUTHORIZED)->where('subject_id', $membership->id)->count());
        $this->assertFalse(app(PlatformAuthority::class)->can($target, PlatformPermission::COMPANIES_VIEW), 'Company access never implies platform rank.');

        $list = $this->actingAs($super)->getJson($path)->assertOk();
        $this->assertSame([(string) $membership->id], collect($list->json('memberships'))->pluck('id')->all());

        // Revocation takes effect on the next request of an existing session.
        $this->actingAs($target)->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk();
        $this->actingAs($super)->postJson("/api/platform/memberships/{$membership->id}/revoke", ['reason' => 'Synthetic revocation'])->assertOk()->assertJsonPath('status', 'inactive');
        $this->actingAs($target)->getJson('/api/company/context')->assertForbidden();
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_MEMBERSHIP_DEACTIVATED)->where('subject_id', $membership->id)->count());

        // Re-authorization reactivates the same membership; a Super Admin's own membership is changed only by another Super Admin.
        $this->actingAs($super)->postJson($path, $body)->assertOk();
        $this->assertSame(1, CompanyMembership::query()->where('user_id', $target->id)->count());
        $other = $this->user('Second Super');
        PlatformAdministrator::query()->create(['user_id' => $other->id, 'tier' => PlatformPermission::TIER_SUPER_ADMIN, 'status' => 'active']);
        $this->actingAs($other)->postJson($path, ['email' => $super->email] + $body)->assertOk();
        $own = CompanyMembership::query()->where('user_id', $super->id)->sole();
        $this->actingAs($super)->postJson("/api/platform/memberships/{$own->id}/revoke", ['reason' => 'self'])->assertStatus(422);
    }

    public function test_administrator_management_refuses_escalation_and_protects_the_last_super_admin(): void
    {
        $super = $this->superAdmin();
        $admin = $this->appointed($super, PlatformPermission::TIER_PLATFORM_ADMIN, [PlatformPermission::COMPANIES_VIEW]);
        $candidate = $this->user('Candidate');

        $this->actingAs($admin)->getJson('/api/platform/administrators')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/platform/administrators', ['email' => $candidate->email, 'tier' => 'platform_hr_admin', 'reason' => 'x'])->assertForbidden();

        $this->actingAs($super)->postJson('/api/platform/administrators', ['email' => $candidate->email, 'tier' => 'platform_hr_admin'])->assertStatus(422);
        $created = $this->actingAs($super)->postJson('/api/platform/administrators', ['email' => $candidate->email, 'tier' => 'platform_hr_admin', 'reason' => 'Appoint HR'])->assertCreated();
        $id = $created->json('id');
        $this->actingAs($super)->postJson('/api/platform/administrators', ['email' => $candidate->email, 'tier' => 'platform_admin', 'reason' => 'again'])->assertStatus(422);

        // Delegation limits: tier ceiling, Super-Admin-only keys, no self-grant.
        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/grants", ['permission' => PlatformPermission::COMPANIES_ONBOARD, 'reason' => 'x'])->assertStatus(422);
        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/grants", ['permission' => PlatformPermission::SECURITY_MANAGE, 'reason' => 'x'])->assertStatus(422);
        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/grants", ['permission' => PlatformPermission::AUDIT_READ, 'reason' => 'Audit for HR'])->assertOk();
        $this->assertTrue($this->platform->can($candidate, PlatformPermission::AUDIT_READ));
        $this->actingAs($candidate)->getJson('/api/platform/audit')->assertOk();
        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/grants/revoke", ['permission' => PlatformPermission::AUDIT_READ, 'reason' => 'Revoke audit'])->assertOk();
        $this->actingAs($candidate)->getJson('/api/platform/audit')->assertForbidden();

        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/status", ['status' => 'inactive', 'reason' => 'Deactivate'])->assertOk();
        $this->actingAs($candidate)->getJson('/api/platform/me')->assertForbidden();
        $this->actingAs($super)->postJson("/api/platform/administrators/{$id}/status", ['status' => 'active', 'reason' => 'Reactivate'])->assertOk();

        // The last active Super Admin cannot be deactivated (service and database).
        $own = PlatformAdministrator::query()->where('user_id', $super->id)->sole();
        $others = PlatformAdministrator::query()->where('tier', 'super_admin')->where('status', 'active')->where('id', '!=', $own->id)->count();
        if ($others === 0) {
            $this->actingAs($super)->postJson("/api/platform/administrators/{$own->id}/status", ['status' => 'inactive', 'reason' => 'x'])->assertStatus(422);
            $this->assertSame('active', $own->fresh()->status);
        }
        $list = $this->actingAs($super)->getJson('/api/platform/administrators')->assertOk();
        $row = collect($list->json('administrators'))->firstWhere('id', $id);
        $this->assertSame(['platform.companies.view', 'platform.audit.read'], $row['delegable']);
    }

    public function test_audit_viewer_is_permission_gated_filterable_paginated_and_redacted(): void
    {
        $super = $this->superAdmin();
        $hr = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::AUDIT_READ]);
        $viewOnly = $this->appointed($super, PlatformPermission::TIER_PLATFORM_HR_ADMIN, [PlatformPermission::COMPANIES_VIEW]);
        $company = $this->company();
        $this->platform->authorizeMembership($super, $company, $this->user('Audited'), false, false, 'Audit sample');
        PlatformAuditEvent::query()->create([
            'acting_user_id' => null, 'action_kind' => PlatformAuditEvent::ACTION_SUPER_ADMIN_BOOTSTRAPPED, 'subject_kind' => 'platform_administrator',
            'subject_id' => 'synthetic', 'company_id' => null, 'previous_value' => null, 'source' => 'console', 'acted_at' => now(), 'reason' => 'Synthetic console row',
            'new_value' => ['tier' => 'super_admin', 'console' => ['command' => 'hrms:x', 'os_account' => 'secret-os-user', 'host' => 'secret-host', 'db_role' => 'postgres'], 'remember_token' => 'secret-value'],
        ]);

        $this->actingAs($viewOnly)->getJson('/api/platform/audit')->assertForbidden();
        $this->actingAs($super)->getJson('/api/platform/audit?action=bogus')->assertStatus(422);

        $page = $this->actingAs($hr)->getJson('/api/platform/audit?company_id='.$company->id)->assertOk();
        $this->assertSame(1, $page->json('total'));
        $this->assertSame('platform_membership_authorized', $page->json('events.0.action_kind'));
        $this->assertSame($company->company_name, $page->json('events.0.company'));
        $this->assertSame('Audit sample', $page->json('events.0.reason'));

        $console = $this->actingAs($hr)->getJson('/api/platform/audit?action=platform_super_admin_bootstrapped&from='.now()->toDateString().'&to='.now()->toDateString())->assertOk();
        $event = collect($console->json('events'))->firstWhere('subject_id', 'synthetic');
        $this->assertSame(['tier' => 'super_admin', 'console' => ['command' => 'hrms:x'], 'remember_token' => '[redacted]'], $event['new_value']);
        $this->assertSame('Console / database owner', $event['actor']);
        $this->assertStringNotContainsString('secret', $console->getContent());

        $this->assertSame(25, $this->actingAs($hr)->getJson('/api/platform/audit?page=1')->json('per_page'));
        $this->assertSame([], $this->actingAs($hr)->getJson('/api/platform/audit?page=99999')->json('events'));
        $this->assertNull(PlatformManagementController::redact('not-an-array'));
    }

    public function test_platform_rank_does_not_open_company_endpoints_and_non_platform_users_are_refused(): void
    {
        $super = $this->superAdmin();
        $company = $this->company();
        $member = $this->user('Company only');
        $this->platform->authorizeMembership($super, $company, $member, true, true, 'Company member');

        // A Super Admin without a membership still has no company context.
        $this->actingAs($super)->withSession([CompanyContext::SESSION_KEY => $company->id])->getJson('/api/employees')->assertForbidden();
        // A company member has no platform management access.
        $this->actingAs($member);
        foreach ([['post', '/api/platform/companies'], ['get', '/api/platform/administrators'], ['get', '/api/platform/audit'], ['get', "/api/platform/companies/{$company->id}/memberships"]] as [$method, $url]) {
            $this->json(strtoupper($method), $url, ['reason' => 'x'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/platform/companies', [])->assertUnauthorized();
    }
}
