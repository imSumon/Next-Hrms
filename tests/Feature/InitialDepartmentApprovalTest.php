<?php

namespace Tests\Feature;

use App\Employees\InitialDepartmentApprovalRegistry;
use App\Employees\InitialDepartmentSourceResolver;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B4C: authenticated HR approval of initial department decisions.
 *
 * The pending migration 2026_11_15_100000 (action-grant CHECK) is applied inside
 * this test's own transaction only, so it is rolled back with every fixture; the
 * persistent proedge_new_hrms_test schema and migrations table are not changed.
 */
class InitialDepartmentApprovalTest extends EmployeeDatabaseTestCase
{
    private const SOURCE = 'synthetic_legacy';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
        $this->assertGreaterThanOrEqual(1, DB::transactionLevel(), 'The CHECK change must run inside the rollback transaction.');
        // Apply the CHECK only while the migration is still pending. Once it is recorded, later
        // migrations own the full action list and re-running it would drop their keys.
        if (! DB::table('migrations')->where('migration', '2026_11_15_100000_add_approve_initial_employment_facts_action_grant')->exists()) {
            (require base_path('database/migrations/2026_11_15_100000_add_approve_initial_employment_facts_action_grant.php'))->up();
        }
    }

    public function test_a_valid_independent_approval_lets_another_authorized_user_import_with_full_audit(): void
    {
        $s = $this->scenario();
        $approval = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json();
        $this->assertSame($s['approver']->id, $approval['approver_user_id']);
        $this->assertSame(strtoupper(hash('sha256', $s['artifact'])), $approval['artifact_sha256']);
        $this->assertSame('attendance_payroll_action_grants:approve_initial_employment_facts', $approval['authorization_basis']);
        $event = AuditEvent::query()->where('subject_id', $approval['approval_id'])->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED)->sole();
        $this->assertSame($s['approver']->id, $event->acting_user_id);

        $this->actingAs($s['importer']);
        $result = $this->registry()->applyApproved($s['company']->id, $approval['approval_id'], $s['artifact'], $s['cutover']);
        $this->assertCount(2, $result['created']);
        $facts = EmploymentAssignment::query()->where('company_id', $s['company']->id)->get();
        $this->assertCount(2, $facts);
        $this->assertTrue($facts->every(fn (EmploymentAssignment $f): bool => $f->source === 'migration' && str_contains($f->reason, $approval['approval_id']) && $f->created_by_user_id === $s['importer']->id));
        $applied = AuditEvent::query()->where('subject_id', $approval['approval_id'])->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_IMPORT_APPLIED)->sole();
        $this->assertSame($s['importer']->id, $applied->acting_user_id);
        $this->assertSame($s['approver']->id, $applied->new_value['approver_user_id']);
        $this->assertSame($approval['artifact_sha256'], $applied->new_value['artifact_sha256']);
        $this->assertSame($approval['authorization_basis'], $applied->new_value['authorization_basis']);
        $this->assertSame($s['importer']->id, $applied->new_value['importing_user_id']);
    }

    public function test_approver_identity_cannot_be_forged_through_the_request_the_file_or_the_audit_table(): void
    {
        $s = $this->scenario();
        // A request naming an approver is refused; a name inside the file is ignored.
        $this->approveAs($s['approver'], $s, $s['artifact'], ['approved_by' => $s['importer']->id])->assertUnprocessable();
        $text = json_encode(json_decode($s['artifact'], true) + ['approved_by' => $s['importer']->id, 'approver_user_id' => $s['importer']->id]);
        $approval = $this->approveAs($s['approver'], $s, $text)->assertCreated()->json();
        $this->assertSame($s['approver']->id, $approval['approver_user_id']);

        // A hand-written approval row whose payload names someone other than its writer is not trusted.
        $forgedId = strtoupper((string) Str::ulid());
        $this->actingAs($s['importer']);
        app(\App\Audit\EmployeeAuditTrail::class)->record($s['company']->id, AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL, $forgedId, AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED, null, [
            'approval_id' => $forgedId, 'company_id' => $s['company']->id, 'cutover_date' => $s['cutover'], 'artifact_sha256' => strtoupper(hash('sha256', $s['artifact'])),
            'approver_user_id' => $s['approver']->id, 'authorization_basis' => 'forged', 'expires_at' => now()->addDay()->toIso8601String(),
        ]);
        $this->assertRefused($s, $forgedId, $s['artifact'], $s['cutover'], 'inconsistent');
        $this->assertRefused($s, strtoupper((string) Str::ulid()), $s['artifact'], $s['cutover'], 'Unknown approval');
    }

    public function test_unauthorized_or_inactive_approvers_cannot_approve(): void
    {
        $s = $this->scenario();
        $this->approveAs($s['outsider'], $s, $s['artifact'])->assertForbidden();
        $inactive = $this->member($s['company'], false, 'inactive');
        $this->grant($inactive, $s['company']);
        $this->actingAs($inactive)->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $this->postJson('/api/initial-department-approvals', ['artifact' => $s['artifact']])->assertForbidden();

        // The service refuses too, independently of the route middleware.
        $this->actingAs($s['outsider']);
        $this->expectException(AuthorizationException::class);
        $this->registry()->approve($s['company']->id, $s['artifact'], null);
    }

    public function test_revoked_expired_or_no_longer_authorized_approvals_are_refused(): void
    {
        $s = $this->scenario();
        $revoked = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $this->postJson('/api/initial-department-approvals/'.$revoked.'/revoke', ['reason' => 'Decision list changed'])->assertOk();
        $this->postJson('/api/initial-department-approvals/'.$revoked.'/revoke', ['reason' => 'Again'])->assertUnprocessable();
        $this->assertRefused($s, $revoked, $s['artifact'], $s['cutover'], 'revoked');

        $withdrawn = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        AttendancePayrollActionGrant::query()->where('company_id', $s['company']->id)->where('user_id', $s['approver']->id)->delete();
        $this->assertRefused($s, $withdrawn, $s['artifact'], $s['cutover'], 'no longer holds');
        $this->grant($s['approver'], $s['company']);

        $expiring = $this->approveAs($s['approver'], $s, $s['artifact'], ['expires_at' => now()->addHour()->toIso8601String()])->assertCreated()->json('approval_id');
        $this->travel(2)->hours();
        $this->assertRefused($s, $expiring, $s['artifact'], $s['cutover'], 'expired');
    }

    public function test_a_modified_file_another_company_or_another_cutover_is_refused(): void
    {
        $s = $this->scenario();
        $approval = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $this->assertRefused($s, $approval, $s['artifact'].' ', $s['cutover'], 'SHA-256 differs');
        $this->assertRefused($s, $approval, $s['artifact'], $this->day(-29), 'another cut-over date');

        $other = $this->scenario('Other');
        $this->actingAs($other['importer']);
        try {
            $this->registry()->applyApproved($other['company']->id, $approval, $s['artifact'], $s['cutover']);
            $this->fail('A foreign approval must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Unknown approval', $exception->getMessage());
        }
        // An artifact naming another company cannot be approved in this company.
        $foreign = json_encode(['company_id' => $other['company']->id] + json_decode($s['artifact'], true));
        $this->approveAs($s['approver'], $s, $foreign)->assertUnprocessable();
        $this->assertSame(0, EmploymentAssignment::query()->whereIn('company_id', [$s['company']->id, $other['company']->id])->count());
    }

    public function test_self_approval_and_unauthorized_importers_are_refused_without_writes(): void
    {
        $s = $this->scenario();
        $approval = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $audits = AuditEvent::query()->count();

        CompanyMembership::query()->where('user_id', $s['approver']->id)->update(['can_manage_employees' => true]);
        $this->actingAs($s['approver']);
        try {
            $this->registry()->applyApproved($s['company']->id, $approval, $s['artifact'], $s['cutover']);
            $this->fail('Self-approval must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('cannot be the approver', $exception->getMessage());
        }

        $this->actingAs($s['outsider']);
        try {
            $this->registry()->applyApproved($s['company']->id, $approval, $s['artifact'], $s['cutover']);
            $this->fail('An importer without employee management must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('manage employees', $exception->getMessage());
        }
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
        $this->assertSame($audits, AuditEvent::query()->count());
    }

    public function test_the_command_requires_a_recorded_approval_to_apply_and_its_dry_run_needs_none(): void
    {
        $proEdge = InitialDepartmentSourceResolver::PROEDGE_COMPANY_ID;
        $actor = $this->member(Company::query()->findOrFail($proEdge), true, 'active');
        $facts = EmploymentAssignment::query()->count();
        $this->artisan('hrms:import-proedge-initial-departments', ['--cutover' => $this->day(-1), '--apply' => true, '--actor' => $actor->id])
            ->expectsOutputToContain('--apply needs --approval')
            ->assertExitCode(1);
        $this->artisan('hrms:import-proedge-initial-departments', ['--cutover' => $this->day(-1)])->assertExitCode(0);
        $this->assertSame($facts, EmploymentAssignment::query()->count());
    }

    public function test_the_list_shows_only_this_company_with_active_expired_revoked_and_applied_statuses(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('Other');
        $foreign = $this->approveAs($other['approver'], $other, $other['artifact'])->assertCreated()->json('approval_id');

        $applied = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $this->actingAs($s['importer']);
        $this->registry()->applyApproved($s['company']->id, $applied, $s['artifact'], $s['cutover']);
        $revoked = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $this->postJson('/api/initial-department-approvals/'.$revoked.'/revoke', ['reason' => 'Decision list changed'])->assertOk();
        $expired = $this->approveAs($s['approver'], $s, $s['artifact'], ['expires_at' => now()->addHour()->toIso8601String()])->assertCreated()->json('approval_id');
        $active = $this->approveAs($s['approver'], $s, $s['artifact'])->assertCreated()->json('approval_id');
        $this->travel(2)->hours();

        $this->actingAs($s['approver'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $body = $this->getJson('/api/initial-department-approvals')->assertOk()->json();
        $this->assertSame($s['company']->id, $body['company_id']);
        $statuses = collect($body['data'])->pluck('status', 'approval_id')->all();
        $this->assertEqualsCanonicalizing([$applied => 'applied', $revoked => 'revoked', $expired => 'expired', $active => 'active'], $statuses);
        $this->assertArrayNotHasKey($foreign, $statuses, 'Another company\'s approval is never listed.');
        $row = collect($body['data'])->firstWhere('approval_id', $active);
        $this->assertSame($s['cutover'], $row['cutover_date']);
        $this->assertSame(strtoupper(hash('sha256', $s['artifact'])), $row['artifact_sha256']);
        $this->assertSame($s['approver']->id, $row['approver_user_id']);
        $this->assertTrue($row['approver_still_authorized']);
        $this->assertNotNull($row['approved_at']);
        $this->assertNotNull($row['expires_at']);
        $this->assertSame('Decision list changed', collect($body['data'])->firstWhere('approval_id', $revoked)['revocation_reason']);
        $this->assertNotNull(collect($body['data'])->firstWhere('approval_id', $applied)['applied_at']);

        // The other company's approver sees only their own company's approval.
        $this->actingAs($other['approver'])->withSession([CompanyContext::SESSION_KEY => $other['company']->id]);
        $this->assertSame([$foreign], collect($this->getJson('/api/initial-department-approvals')->assertOk()->json('data'))->pluck('approval_id')->all());
    }

    public function test_the_preview_shows_each_employee_keeps_unconfirmed_rows_excluded_and_writes_nothing(): void
    {
        $s = $this->scenario();
        $before = $this->persistentCounts();

        $this->actingAs($s['approver'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $preview = $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $s['artifact']])->assertOk()->json();

        $this->assertSame($before, $this->persistentCounts(), 'A preview creates no approval, assignment, grant or audit event.');
        $this->assertSame($s['company']->id, $preview['company_id']);
        $this->assertSame($s['cutover'], $preview['cutover_date']);
        $this->assertSame(strtoupper(hash('sha256', $s['artifact'])), $preview['artifact_sha256']);
        $this->assertTrue($preview['approvable']);
        $this->assertSame(1, $preview['decisions']);
        $this->assertSame(['create' => 2, 'match' => 0, 'excluded' => 1, 'conflict' => 0, 'hr_confirmation_required' => 1, 'by_reason' => ['hr_confirmation_required' => 1]], $preview['summary']);
        $rows = collect($preview['rows'])->keyBy('employee_source_key');
        $this->assertSame(['create', null, null, 'Operations', false], [$rows['A1']['outcome'], $rows['A1']['reason'], $rows['A1']['decision'], $rows['A1']['proposed_department_name'], $rows['A1']['requires_hr_confirmation']]);
        $this->assertSame(['create', null, 'include', 'Human Resources', true], [$rows['A2']['outcome'], $rows['A2']['reason'], $rows['A2']['decision'], $rows['A2']['proposed_department_name'], $rows['A2']['requires_hr_confirmation']]);
        // A3 needs HR confirmation and the file does not include it: it stays excluded.
        $this->assertSame(['excluded', 'hr_confirmation_required', null, 'Human Resources', true], [$rows['A3']['outcome'], $rows['A3']['reason'], $rows['A3']['decision'], $rows['A3']['proposed_department_name'], $rows['A3']['requires_hr_confirmation']]);
        $this->assertSame('AP-North-A3', $rows['A3']['employee_code']);
        $this->assertSame($s['cutover'], $rows['A1']['effective_from']);

        // The preview matches what approve() then records.
        $approval = $this->postJson('/api/initial-department-approvals', ['artifact' => $s['artifact']])->assertCreated()->json();
        $this->assertSame($preview['artifact_sha256'], $approval['artifact_sha256']);
        $this->assertSame($preview['summary']['create'], $approval['planned_creates']);
    }

    public function test_the_preview_refuses_invalid_files_another_company_and_conflicts_without_writes(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('Other');
        $before = $this->persistentCounts();
        $this->actingAs($s['approver'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);

        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => 'not json'])->assertUnprocessable()->assertJsonPath('errors.artifact.0', 'The HR decision file is not valid JSON.');
        $this->postJson('/api/initial-department-approvals/preview', [])->assertUnprocessable()->assertJsonValidationErrors('artifact');
        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $s['artifact'], 'company_id' => $other['company']->id])->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $foreign = json_encode(['company_id' => $other['company']->id] + json_decode($s['artifact'], true));
        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $foreign])->assertUnprocessable()->assertJsonPath('errors.artifact.0', 'The HR approval artifact is for another company.');

        // A1's employee mirror names another department: a conflict, shown but not approvable.
        Employee::query()->where('company_id', $s['company']->id)->where('source_key', 'A1')->update(['department_id' => Department::query()->where('company_id', $s['company']->id)->where('source_key', '1')->value('id')]);
        $conflict = $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $s['artifact']])->assertUnprocessable()->json();
        $this->assertSame(InitialDepartmentApprovalRegistry::CONFLICT_MESSAGE, $conflict['errors']['artifact'][0]);
        $this->assertFalse($conflict['preview']['approvable']);
        $this->assertSame(['conflict', 'department_mirror_differs'], [collect($conflict['preview']['rows'])->firstWhere('employee_source_key', 'A1')['outcome'], collect($conflict['preview']['rows'])->firstWhere('employee_source_key', 'A1')['reason']]);
        $this->postJson('/api/initial-department-approvals', ['artifact' => $s['artifact']])->assertUnprocessable();

        $this->assertSame($before, $this->persistentCounts());
    }

    public function test_list_and_preview_need_the_grant_an_active_membership_and_the_selected_company(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('Other');

        $this->actingAs($s['outsider'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $this->getJson('/api/initial-department-approvals')->assertForbidden();
        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $s['artifact']])->assertForbidden();

        $inactive = $this->member($s['company'], false, 'inactive');
        $this->grant($inactive, $s['company']);
        $this->actingAs($inactive)->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $this->getJson('/api/initial-department-approvals')->assertForbidden();
        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $s['artifact']])->assertForbidden();

        // An approver of one company cannot select another company to read or preview it.
        $this->actingAs($s['approver'])->withSession([CompanyContext::SESSION_KEY => $other['company']->id]);
        // M2 (D-LOCAL-03): an unauthorized selection is refused and never falls back to another company.
        $this->getJson('/api/initial-department-approvals')->assertForbidden();
        $this->actingAs($other['outsider'])->withSession([CompanyContext::SESSION_KEY => $other['company']->id]);
        $this->getJson('/api/initial-department-approvals')->assertForbidden();

        // The service refuses too, independently of the route middleware.
        $this->actingAs($s['outsider']);
        $this->expectException(AuthorizationException::class);
        $this->registry()->preview($s['company']->id, $s['artifact']);
    }

    public function test_surrounding_whitespace_and_a_trailing_newline_survive_preview_approval_and_import_verification(): void
    {
        $s = $this->scenario();
        // A pretty-printed file as an editor saves it: leading whitespace, CRLF and trailing newlines.
        $file = "\n  ".json_encode(json_decode($s['artifact'], true), JSON_PRETTY_PRINT)."\r\n\n";
        $sha = strtoupper(hash('sha256', $file));
        $this->assertNotSame($sha, strtoupper(hash('sha256', trim($file))), 'The fixture must differ from its trimmed form.');

        $this->actingAs($s['approver'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $this->assertSame($sha, $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $file])->assertOk()->json('artifact_sha256'));
        $approval = $this->postJson('/api/initial-department-approvals', ['artifact' => $file])->assertCreated()->json();
        $this->assertSame($sha, $approval['artifact_sha256']);
        $this->assertSame($sha, AuditEvent::query()->where('subject_id', $approval['approval_id'])->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED)->sole()->new_value['artifact_sha256']);

        // The importer's check (verify(), read only) accepts exactly these bytes and refuses the trimmed text.
        $facts = EmploymentAssignment::query()->count();
        $this->assertSame($approval['approval_id'], $this->registry()->verify($s['company']->id, $approval['approval_id'], $file, $s['cutover'], $s['importer']->id)['approval_id']);
        try {
            $this->registry()->verify($s['company']->id, $approval['approval_id'], trim($file), $s['cutover'], $s['importer']->id);
            $this->fail('A trimmed file must not match the approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SHA-256 differs', $exception->getMessage());
        }
        $this->assertSame($facts, EmploymentAssignment::query()->count());

        // Only artifact is exempt: other fields are still trimmed by the middleware; authorization is unchanged.
        $this->assertSame(['data' => 'x'], $this->app->make(\Illuminate\Foundation\Http\Middleware\TrimStrings::class)
            ->handle(\Illuminate\Http\Request::create('/', 'POST', ['data' => '  x  ']), fn ($request) => response()->json($request->only('data')))->getData(true));
        $this->postJson('/api/initial-department-approvals/'.$approval['approval_id'].'/revoke', ['reason' => '   '])->assertUnprocessable();
        $this->actingAs($s['outsider'])->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);
        $this->postJson('/api/initial-department-approvals/preview', ['artifact' => $file])->assertForbidden();
    }

    /**
     * @return array<string, int>
     */
    private function persistentCounts(): array
    {
        $counts = [];
        foreach (['audit_events', 'employment_assignments', 'attendance_payroll_action_grants', 'users', 'company_memberships'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $label = 'North'): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Approval '.$label, 'status' => 'Active']);
        $departments = [];
        foreach (['1' => 'Human Resources', '2' => 'Operations'] as $key => $name) {
            $departments[$key] = (new Department)->forceFill(['company_id' => $company->id, 'name' => $name, 'status' => 'Active', 'source_system' => self::SOURCE, 'source_key' => $key]);
            $departments[$key]->save();
        }
        $legacy = [];
        foreach (['A1' => '2', 'A2' => '1', 'A3' => '1'] as $key => $department) {
            $employee = (new Employee)->forceFill(['company_id' => $company->id, 'employee_code' => 'AP-'.$label.'-'.$key, 'display_name' => 'Synthetic '.$key, 'source_system' => self::SOURCE, 'source_key' => $key]);
            $employee->save();
            EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $this->day(-100), 'last_working_date' => null, 'episode_status' => 'Open']);
            $legacy[$key] = $department;
        }
        $this->sources[$company->id] = ['source_system' => self::SOURCE, 'legacy' => $legacy, 'confirmation_required' => ['1']];
        $sources = $this->sources;
        $this->app->instance(InitialDepartmentSourceResolver::class, new class($sources) extends InitialDepartmentSourceResolver
        {
            public function __construct(private array $map) {}

            public function forCompany(string $companyId): ?array
            {
                return $this->map[$companyId] ?? null;
            }
        });
        $approver = $this->member($company, false, 'active');
        $this->grant($approver, $company);
        $cutover = $this->day(-30);

        return [
            'company' => $company,
            'approver' => $approver,
            'importer' => $this->member($company, true, 'active'),
            'outsider' => $this->member($company, false, 'active'),
            'cutover' => $cutover,
            // A2 (Human Resources) is approved for inclusion; A3 (Human Resources) is not, so it stays excluded.
            'artifact' => json_encode(['company_id' => $company->id, 'cutover_date' => $cutover, 'decisions' => [['employee_source_key' => 'A2', 'department_source_key' => '1', 'decision' => 'include']]]),
        ];
    }

    /** @var array<string, array<string, mixed>> */
    private array $sources = [];

    private function member(Company $company, bool $manageEmployees, string $status): User
    {
        $user = User::query()->create(['name' => 'Synthetic Member', 'email' => 'm-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => $status, 'can_manage_employees' => $manageEmployees, 'can_manage_organization_masters' => false]);

        return $user;
    }

    private function grant(User $user, Company $company): void
    {
        AttendancePayrollActionGrant::query()->create(['company_id' => $company->id, 'user_id' => $user->id, 'action_key' => AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS, 'authorized_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function approveAs(User $user, array $s, string $artifact, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($user)->withSession([CompanyContext::SESSION_KEY => $s['company']->id]);

        return $this->postJson('/api/initial-department-approvals', ['artifact' => $artifact] + $extra);
    }

    private function registry(): InitialDepartmentApprovalRegistry
    {
        return app(InitialDepartmentApprovalRegistry::class);
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private function assertRefused(array $s, string $approvalId, string $artifact, string $cutover, string $message): void
    {
        $facts = EmploymentAssignment::query()->where('company_id', $s['company']->id)->count();
        $this->actingAs($s['importer']);
        try {
            $this->registry()->applyApproved($s['company']->id, $approvalId, $artifact, $cutover);
            $this->fail('The import should have been refused: '.$message);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
        $this->assertSame($facts, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
    }

    private function day(int $offset): string
    {
        return Carbon::now('UTC')->startOfDay()->addDays($offset)->toDateString();
    }
}
