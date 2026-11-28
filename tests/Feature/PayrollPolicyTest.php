<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\PayrollPolicyVersion;
use App\Models\User;
use App\Payroll\Calculation\CalculationBasis;
use App\Payroll\Calculation\PayrollMonth;
use App\Payroll\Policy\PayrollPolicyDatabaseErrors;
use App\Payroll\Policy\PayrollPolicyLock;
use App\Payroll\Policy\PayrollPolicyRegistry;
use App\Payroll\Policy\PayrollPolicyResolver;
use App\Payroll\Policy\PayrollPolicyUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M2A-S2: payroll policy registry, resolver, API and database guards.
 *
 * Authored at PAY-M2A-S2, extended at PAY-M2A-T for safeguards R-S2-01 to R-S2-04.
 * Every test needs the migration 2026_11_29_090000_create_payroll_policy_versions
 * applied to proedge_new_hrms_test. Synthetic companies only; each test runs in
 * a rolled-back transaction (DatabaseTransactions), so nothing persists.
 */
class PayrollPolicyTest extends EmployeeDatabaseTestCase
{
    public function test_a_new_draft_defaults_to_actual_calendar_days_without_rounding_and_is_audited(): void
    {
        [$company, $user] = $this->company('Synthetic PP Default');

        $draft = $this->registry()->createDraft($company->id, []);

        $this->assertSame([PayrollPolicyVersion::STATE_DRAFT, 1, 1, null, 'calendar_days', false, $user->id], [
            $draft->state, $draft->version_number, $draft->revision, $draft->effective_from, $draft->calculation_basis, $draft->round_net_to_whole_taka, $draft->created_by_user_id,
        ]);
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $draft->id)->sole();
        $this->assertSame([AuditEvent::SUBJECT_PAYROLL_POLICY_VERSION, AuditEvent::ACTION_PAYROLL_POLICY_DRAFT_CREATED], [$audit->subject_kind, $audit->action_kind]);
    }

    public function test_exactly_two_calculation_bases_are_accepted(): void
    {
        [$company] = $this->company('Synthetic PP Bases');
        $this->assertSame(['calendar_days', 'fixed_30'], array_map(fn (CalculationBasis $b): string => $b->value, CalculationBasis::cases()));
        $this->refused(fn () => $this->registry()->createDraft($company->id, ['calculation_basis' => 'fixed_30_deduction']), 'calculation_basis');
        $draft = $this->registry()->createDraft($company->id, ['calculation_basis' => 'fixed_30', 'round_net_to_whole_taka' => true]);
        $this->assertSame(['fixed_30', true], [$draft->calculation_basis, $draft->round_net_to_whole_taka]);
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $draft->id)->update(['calculation_basis' => 'formula', 'revision' => 2]), '23514');
    }

    public function test_only_one_draft_per_company_and_companies_are_isolated(): void
    {
        [$company, $user] = $this->company('Synthetic PP One Draft');
        [$other] = $this->company('Synthetic PP One Draft Other');
        $this->actingAs($user);
        $this->registry()->createDraft($company->id, []);

        $this->refused(fn () => $this->registry()->createDraft($company->id, []), 'request');
        // Database backstop: a second draft row is refused by the partial unique index.
        $this->assertRefusedState(fn () => PayrollPolicyVersion::query()->create(['company_id' => $company->id, 'version_number' => 9, 'calculation_basis' => 'calendar_days', 'created_by_user_id' => $user->id, 'updated_by_user_id' => $user->id]), '23505');
        // Another company has its own draft and version numbers.
        $this->assertSame(1, $this->registry()->createDraft($other->id, [])->version_number);
        $this->assertCount(1, $this->registry()->versions($company->id));
        $this->assertCount(1, $this->registry()->versions($other->id));
        $this->expectException(NotFoundHttpException::class);
        $this->registry()->find($other->id, $this->registry()->versions($company->id)->first()->id);
    }

    public function test_draft_updates_are_validated_audited_and_need_the_current_revision(): void
    {
        [$company] = $this->company('Synthetic PP Update');
        $draft = $this->registry()->createDraft($company->id, []);

        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['effective_from' => '2027-01-01']), 'expected_revision');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => '1', 'effective_from' => '2027-01-01']), 'expected_revision');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'effective_from' => '2027-01-15']), 'effective_from');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'effective_from' => '2027-02-30']), 'effective_from');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'round_net_to_whole_taka' => 'yes']), 'round_net_to_whole_taka');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'state' => 'published']), 'request');
        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1]), 'request');

        $updated = $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'effective_from' => '2027-01-01', 'calculation_basis' => 'fixed_30']);
        $this->assertSame(['2027-01-01', 'fixed_30', 2], [$updated->effective_from->format('Y-m-d'), $updated->calculation_basis, $updated->revision]);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $draft->id)->where('action_kind', AuditEvent::ACTION_PAYROLL_POLICY_DRAFT_UPDATED)->count());

        // A stale revision is a 409 and changes nothing.
        $this->expectConflict(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'calculation_basis' => 'calendar_days']));
        $this->assertSame('fixed_30', $draft->refresh()->calculation_basis);
    }

    public function test_publishing_freezes_the_configuration(): void
    {
        [$company] = $this->company('Synthetic PP Publish');
        $draft = $this->registry()->createDraft($company->id, []);
        $this->refused(fn () => $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 1]), 'effective_from');
        $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'effective_from' => '2027-01-01']);

        $published = $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 2]);
        $this->assertSame([PayrollPolicyVersion::STATE_PUBLISHED, 3], [$published->state, $published->revision]);
        $this->assertNotNull($published->published_at);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $draft->id)->where('action_kind', AuditEvent::ACTION_PAYROLL_POLICY_PUBLISHED)->count());

        $this->refused(fn () => $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 3, 'calculation_basis' => 'fixed_30']), 'request');
        $this->refused(fn () => $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 3]), 'request');
        // Database guard: published configuration can't change and nothing can be deleted.
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $draft->id)->update(['calculation_basis' => 'fixed_30', 'revision' => 4]), 'P0001');
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $draft->id)->delete(), 'P0001');
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $draft->id)->update(['state' => 'draft', 'published_at' => null, 'published_by_user_id' => null, 'revision' => 4]), 'P0001');
    }

    public function test_only_one_published_policy_per_effective_month(): void
    {
        [$company] = $this->company('Synthetic PP Same Month');
        $this->publishAt($company, '2027-01-01');
        $second = $this->registry()->createDraft($company->id, ['effective_from' => '2027-01-01']);
        $this->refused(fn () => $this->registry()->publish($company->id, $second->id, ['expected_revision' => 1]), 'effective_from');
    }

    public function test_publication_must_start_after_any_calculated_or_finalized_period(): void
    {
        [$company, $user] = $this->company('Synthetic PP Calculated');
        $this->calculatedRun($company, $user, '2027-02-01', '2027-02-28', 'finalized');
        $draft = $this->registry()->createDraft($company->id, ['effective_from' => '2027-01-01']);
        $this->refused(fn () => $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 1]), 'effective_from');
        $revision = 1;
        foreach (['2027-02-01'] as $month) {
            $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => $revision++, 'effective_from' => $month]);
            $this->refused(fn () => $this->registry()->publish($company->id, $draft->id, ['expected_revision' => $revision]), 'effective_from');
            // The database guard refuses the same publication even if the registry is bypassed.
            $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $draft->id)->update(['state' => 'published', 'published_at' => now(), 'published_by_user_id' => $user->id, 'revision' => $revision + 1]), 'P0001');
        }
        $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => $revision++, 'effective_from' => '2027-03-01']);
        $this->assertSame(PayrollPolicyVersion::STATE_PUBLISHED, $this->registry()->publish($company->id, $draft->id, ['expected_revision' => $revision])->state);
    }

    public function test_only_unused_future_published_policies_can_be_withdrawn(): void
    {
        [$company, $user] = $this->company('Synthetic PP Withdraw');
        $future = now()->startOfMonth()->addMonths(2)->toDateString();
        $past = now()->startOfMonth()->subMonths(2)->toDateString();
        $pastVersion = $this->publishAt($company, $past);
        $futureVersion = $this->publishAt($company, $future);
        $draft = $this->registry()->createDraft($company->id, []);

        // publishAt(): draft at revision 1, published without an edit at revision 2; withdrawal makes it 3.
        $this->assertSame([2, 2], [$pastVersion->revision, $futureVersion->revision]);
        $this->refused(fn () => $this->registry()->withdraw($company->id, $futureVersion->id, ['expected_revision' => 2]), 'reason');
        $this->refused(fn () => $this->registry()->withdraw($company->id, $pastVersion->id, ['expected_revision' => 2, 'reason' => 'Synthetic']), 'request');
        $this->refused(fn () => $this->registry()->withdraw($company->id, $draft->id, ['expected_revision' => 1, 'reason' => 'Synthetic']), 'request');
        // Intentionally stale: the draft-time revision 1 of the published future version.
        $this->expectConflict(fn () => $this->registry()->withdraw($company->id, $futureVersion->id, ['expected_revision' => 1, 'reason' => 'Synthetic']));
        $this->assertSame([PayrollPolicyVersion::STATE_PUBLISHED, PayrollPolicyVersion::STATE_PUBLISHED], [$pastVersion->refresh()->state, $futureVersion->refresh()->state]);

        $withdrawn = $this->registry()->withdraw($company->id, $futureVersion->id, ['expected_revision' => 2, 'reason' => ' Synthetic correction ']);
        $this->assertSame([PayrollPolicyVersion::STATE_WITHDRAWN, 'Synthetic correction', $user->id, 3], [$withdrawn->state, $withdrawn->withdrawal_reason, $withdrawn->withdrawn_by_user_id, $withdrawn->revision]);
        $this->assertSame($future, $withdrawn->effective_from->format('Y-m-d'), 'history is preserved');
        $this->refused(fn () => $this->registry()->withdraw($company->id, $futureVersion->id, ['expected_revision' => 3, 'reason' => 'Again']), 'request');
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $futureVersion->id)->update(['state' => 'published', 'revision' => 4]), 'P0001');
        // The used-policy scenario is in its own test below (PAY-M2A-T-F2): this test keeps an
        // open draft, and the one-draft-per-company rule would refuse publishing another version here.
    }

    /**
     * PAY-M2A-T-F2: a future published policy that a calculated run may have used cannot be
     * withdrawn. Fresh company, no draft; the request is otherwise valid (current revision,
     * reason, future month), so the only refusal reason left is the used-policy rule.
     */
    public function test_a_future_policy_that_a_calculated_run_may_have_used_cannot_be_withdrawn(): void
    {
        [$company, $user] = $this->company('Synthetic PP Used Withdraw');
        $month = now()->startOfMonth()->addMonths(3)->toDateString();
        $version = $this->publishAt($company, $month);
        $this->assertSame([PayrollPolicyVersion::STATE_PUBLISHED, 2], [$version->state, $version->revision]);
        $this->assertTrue($month > $this->registry()->companyToday($company->id), 'the month is in the future, so the date rule does not apply');
        $this->assertSame(0, PayrollPolicyVersion::query()->where('company_id', $company->id)->where('state', PayrollPolicyVersion::STATE_DRAFT)->count());

        // A calculated run for a later period may have used this version.
        $this->calculatedRun($company, $user, now()->startOfMonth()->addMonths(4)->toDateString(), now()->startOfMonth()->addMonths(4)->endOfMonth()->toDateString(), 'draft');
        $auditsBefore = AuditEvent::query()->where('subject_id', $version->id)->orderBy('action_kind')->pluck('action_kind')->all();
        $updatedAt = $version->updated_at?->toIso8601String();

        try {
            DB::transaction(fn () => $this->registry()->withdraw($company->id, $version->id, ['expected_revision' => 2, 'reason' => 'Synthetic used-policy check']));
            $this->fail('A possibly used payroll policy was withdrawn.');
        } catch (ValidationException $exception) {
            $this->assertSame(['request' => ['This payroll policy may already be used by a calculated or finalized payroll run, so it cannot be withdrawn.']], $exception->errors());
        }

        $version->refresh();
        $this->assertSame([PayrollPolicyVersion::STATE_PUBLISHED, 2, $month, null, null, null, $updatedAt], [
            $version->state, $version->revision, $version->effective_from->format('Y-m-d'), $version->withdrawn_by_user_id, $version->withdrawn_at, $version->withdrawal_reason, $version->updated_at?->toIso8601String(),
        ]);
        $this->assertSame($auditsBefore, AuditEvent::query()->where('subject_id', $version->id)->orderBy('action_kind')->pluck('action_kind')->all());
        $this->assertSame([AuditEvent::ACTION_PAYROLL_POLICY_DRAFT_CREATED, AuditEvent::ACTION_PAYROLL_POLICY_PUBLISHED], $auditsBefore);

        // The database guard enforces the same rule on a direct write.
        $this->assertRefusedState(fn () => DB::table('payroll_policy_versions')->where('id', $version->id)->update([
            'state' => 'withdrawn', 'withdrawn_by_user_id' => $user->id, 'withdrawn_at' => now(), 'withdrawal_reason' => 'Synthetic direct write', 'revision' => 3,
        ]), 'P0001');
        $this->assertSame(PayrollPolicyVersion::STATE_PUBLISHED, $version->refresh()->state);
    }

    public function test_resolution_uses_one_published_policy_per_calendar_month(): void
    {
        [$company] = $this->company('Synthetic PP Resolve');
        [$other] = $this->company('Synthetic PP Resolve Other');
        $resolver = app(PayrollPolicyResolver::class);
        $january = $this->publishAt($company, '2027-01-01', 'calendar_days');
        $april = $this->publishAt($company, '2027-04-01', 'fixed_30', true);
        $this->registry()->createDraft($company->id, ['effective_from' => '2027-02-01', 'calculation_basis' => 'fixed_30']);

        $this->assertSame($january->id, $resolver->resolve($company->id, PayrollMonth::fromPeriod('2027-03-01', '2027-03-31'))->versionId, 'a draft is never selected');
        $resolved = $resolver->resolve($company->id, PayrollMonth::fromPeriod('2027-04-01', '2027-04-30'));
        $this->assertSame([$april->id, 2, '2027-04-01', CalculationBasis::Fixed30, true], [$resolved->versionId, $resolved->versionNumber, $resolved->effectiveFrom, $resolved->basis, $resolved->roundNetToWholeTaka]);
        $this->assertSame($april->id, $resolver->resolve($company->id, PayrollMonth::fromPeriod('2027-12-01', '2027-12-31'))->versionId);

        foreach ([[$company->id, '2026-12-01', '2026-12-31'], [$other->id, '2027-04-01', '2027-04-30']] as [$companyId, $start, $end]) {
            try {
                $resolver->resolve($companyId, PayrollMonth::fromPeriod($start, $end));
                $this->fail('A policy was resolved where none applies.');
            } catch (PayrollPolicyUnavailable $e) {
                $this->assertSame(PayrollPolicyUnavailable::NO_PUBLISHED_POLICY, $e->reason);
            }
        }
    }

    public function test_a_withdrawn_policy_is_never_resolved(): void
    {
        [$company] = $this->company('Synthetic PP Resolve Withdrawn');
        $future = now()->startOfMonth()->addMonths(2);
        $version = $this->publishAt($company, $future->toDateString());
        $this->assertSame(2, $version->revision);
        $this->assertSame(PayrollPolicyVersion::STATE_WITHDRAWN, $this->registry()->withdraw($company->id, $version->id, ['expected_revision' => 2, 'reason' => 'Synthetic'])->state);

        $this->expectException(PayrollPolicyUnavailable::class);
        app(PayrollPolicyResolver::class)->resolve($company->id, PayrollMonth::fromPeriod($future->toDateString(), $future->copy()->endOfMonth()->toDateString()));
    }

    public function test_a_failed_audit_rolls_back_the_lifecycle_change(): void
    {
        [$company] = $this->company('Synthetic PP Audit');
        $draft = $this->registry()->createDraft($company->id, ['effective_from' => '2027-01-01']);
        app()->instance(EmployeeAuditTrail::class, new class extends EmployeeAuditTrail
        {
            public function record(string $companyId, string $subjectKind, string $subjectId, string $actionKind, ?array $previous, ?array $new, ?string $reason = null): AuditEvent
            {
                throw new RuntimeException('Synthetic audit failure.');
            }
        });
        try {
            $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 1]);
            $this->fail('The publication did not fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic audit failure.', $e->getMessage());
        } finally {
            app()->forgetInstance(EmployeeAuditTrail::class);
        }
        $this->assertSame([PayrollPolicyVersion::STATE_DRAFT, 1], [$draft->refresh()->state, $draft->revision]);
    }

    public function test_api_requires_the_policy_grant_in_the_active_company(): void
    {
        $company = Company::query()->create(['company_name' => 'Synthetic PP API', 'status' => 'Active']);
        $other = Company::query()->create(['company_name' => 'Synthetic PP API Other', 'status' => 'Active']);
        $user = $this->signInFor($company, true);
        $this->grant($user, $company, AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE);
        $this->grant($user, $other, AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY);
        foreach ([['GET', '/api/payroll/policies'], ['POST', '/api/payroll/policies']] as [$method, $uri]) {
            $this->json($method, $uri, [])->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY);
        }
        $this->assertSame(0, PayrollPolicyVersion::query()->where('company_id', $company->id)->count());
        // Nothing grants the key automatically.
        $this->assertSame(0, AttendancePayrollActionGrant::query()->where('company_id', $company->id)->where('action_key', AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY)->count());
    }

    public function test_api_lifecycle_contract(): void
    {
        $company = Company::query()->create(['company_name' => 'Synthetic PP API Flow', 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        $this->grant($user, $company, AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY);

        $this->getJson('/api/payroll/policies')->assertOk()
            ->assertJsonPath('calculation_bases.0.value', 'calendar_days')
            ->assertJsonPath('calculation_bases.0.default_for_new_drafts', true)
            ->assertJsonCount(2, 'calculation_bases');
        $id = $this->postJson('/api/payroll/policies', [])->assertCreated()
            ->assertJsonPath('state', 'draft')->assertJsonPath('calculation_basis', 'calendar_days')->json('id');
        $this->postJson('/api/payroll/policies', ['company_id' => $company->id])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->patchJson('/api/payroll/policies/'.$id.'?x=1', ['expected_revision' => 1, 'effective_from' => '2027-01-01'])->assertUnprocessable();
        $this->patchJson('/api/payroll/policies/'.$id, ['expected_revision' => 1, 'effective_from' => '2027-01-01'])->assertOk()->assertJsonPath('revision', 2);
        $this->postJson('/api/payroll/policies/'.$id.'/publish', ['expected_revision' => 1])->assertStatus(409);
        $this->postJson('/api/payroll/policies/'.$id.'/publish', ['expected_revision' => 2])->assertOk()->assertJsonPath('state', 'published');
        $this->getJson('/api/payroll/policies/'.$id)->assertOk()->assertJsonPath('effective_from', '2027-01-01');
        $this->getJson('/api/payroll/policies/'.strtoupper((string) Str::ulid()))->assertNotFound();
    }

    /**
     * R-S2-02: the database refuses a direct withdrawal of a current or past published policy.
     */
    public function test_direct_database_writes_cannot_withdraw_a_current_or_past_policy(): void
    {
        [$company, $user] = $this->company('Synthetic PP Direct Withdraw');
        $current = $this->publishAt($company, Carbon::now('Etc/GMT-14')->startOfMonth()->toDateString());
        $past = $this->publishAt($company, Carbon::now('Etc/GMT-14')->startOfMonth()->subMonths(3)->toDateString());
        $future = $this->publishAt($company, Carbon::now('Etc/GMT-14')->startOfMonth()->addMonths(2)->toDateString());
        $withdraw = fn (PayrollPolicyVersion $version) => DB::table('payroll_policy_versions')->where('id', $version->id)->update([
            'state' => 'withdrawn', 'withdrawn_by_user_id' => $user->id, 'withdrawn_at' => now(), 'withdrawal_reason' => 'Synthetic direct write', 'revision' => $version->revision + 1,
        ]);

        $this->assertRefusedState(fn () => $withdraw($current), 'P0001');
        $this->assertRefusedState(fn () => $withdraw($past), 'P0001');
        $this->assertSame(1, DB::transaction(fn () => $withdraw($future)), 'an unused future policy may be withdrawn');
        $this->assertSame([PayrollPolicyVersion::STATE_PUBLISHED, PayrollPolicyVersion::STATE_PUBLISHED], [$current->refresh()->state, $past->refresh()->state]);
    }

    /**
     * R-S2-02 / D-S2-05: the company-local date comes from the attendance-policy time zone, and
     * without one from the latest date anywhere (UTC+14); never from the server time zone.
     */
    public function test_company_local_date_follows_the_company_time_zone(): void
    {
        [$withZone] = $this->company('Synthetic PP Zone');
        [$withoutZone] = $this->company('Synthetic PP No Zone');
        AttendancePolicy::query()->create([
            'company_id' => $withZone->id, 'timezone' => 'Pacific/Pago_Pago', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last',
            'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'correction_fields' => 'status_code',
        ]);

        foreach ([[$withZone, 'Pacific/Pago_Pago'], [$withoutZone, 'Etc/GMT-14']] as [$company, $zone]) {
            $before = Carbon::now($zone)->toDateString();
            $today = $this->registry()->companyToday($company->id);
            $after = Carbon::now($zone)->toDateString();
            $this->assertContains($today, [$before, $after], $zone);
        }
        // UTC-11 and UTC+14 are 25 hours apart, so the two company dates always differ.
        $this->assertNotSame($this->registry()->companyToday($withZone->id), $this->registry()->companyToday($withoutZone->id));
    }

    public function test_a_draft_stays_editable_after_its_effective_month_becomes_unpublishable(): void
    {
        [$company, $user] = $this->company('Synthetic PP Invalidated Draft');
        $draft = $this->registry()->createDraft($company->id, ['effective_from' => '2027-05-01']);
        $this->calculatedRun($company, $user, '2027-06-01', '2027-06-30', 'finalized');

        $this->refused(fn () => $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 1]), 'effective_from');
        $edited = $this->registry()->updateDraft($company->id, $draft->id, ['expected_revision' => 1, 'effective_from' => '2027-07-01']);
        $this->assertSame(PayrollPolicyVersion::STATE_PUBLISHED, $this->registry()->publish($company->id, $edited->id, ['expected_revision' => 2])->state);
    }

    public function test_retrospective_publication_cannot_change_the_policy_of_a_calculated_period(): void
    {
        [$company, $user] = $this->company('Synthetic PP Retrospective');
        $january = $this->publishAt($company, '2027-01-01');
        $this->calculatedRun($company, $user, '2027-03-01', '2027-03-31', 'finalized');
        $march = PayrollMonth::fromPeriod('2027-03-01', '2027-03-31');

        $retro = $this->registry()->createDraft($company->id, ['effective_from' => '2027-02-01', 'calculation_basis' => 'fixed_30']);
        $this->refused(fn () => $this->registry()->publish($company->id, $retro->id, ['expected_revision' => 1]), 'effective_from');
        $this->assertSame($january->id, app(PayrollPolicyResolver::class)->resolve($company->id, $march)->versionId);

        // A retrospective month after the latest calculated period is allowed (D-S2-04).
        $this->registry()->updateDraft($company->id, $retro->id, ['expected_revision' => 1, 'effective_from' => '2027-04-01']);
        $this->registry()->publish($company->id, $retro->id, ['expected_revision' => 2]);
        $this->assertSame($january->id, app(PayrollPolicyResolver::class)->resolve($company->id, $march)->versionId);
    }

    /**
     * R-S2-01 / R-S2-04 (single session, not a concurrency test): lifecycle actions take the
     * exclusive company advisory lock and resolution inside a transaction takes the shared one,
     * on the same keys, held until the transaction ends.
     */
    public function test_registry_and_resolver_use_the_same_company_advisory_lock(): void
    {
        [$company] = $this->company('Synthetic PP Locks');
        $locks = fn (string $mode): int => (int) DB::selectOne(
            "select count(*) n from pg_locks where locktype = 'advisory' and pid = pg_backend_pid() and classid::bigint = ? and objid::bigint = (hashtext(?)::bigint & 4294967295) and objsubid = 2 and mode = ?",
            [PayrollPolicyLock::NAMESPACE_KEY, $company->id, $mode],
        )->n;
        $this->assertSame(0, $locks('ExclusiveLock'));

        DB::transaction(function () use ($company, $locks): void {
            $this->publishAt($company, '2027-01-01');
            $this->assertSame(1, $locks('ExclusiveLock'), 'held after the registry call until the transaction ends');
            app(PayrollPolicyResolver::class)->resolve($company->id, PayrollMonth::fromPeriod('2027-01-01', '2027-01-31'));
            $this->assertSame(1, $locks('ShareLock'));
        });
    }

    public function test_safe_errors_never_expose_runtime_details(): void
    {
        $errors = app(PayrollPolicyDatabaseErrors::class);
        Log::spy();
        $secret = 'SELECT * FROM payroll_policy_versions WHERE id = SECRET-MARKER-123 at /var/app/Secret.php';
        $pdo = new PDOException('SQLSTATE[XX000]: '.$secret);
        $pdo->errorInfo = ['XX000', 7, 'ERROR: '.$secret.' DETAIL: Key (secret)=(SECRET-MARKER-123) constraint "forged_secret_name"'];
        $unexpected = $errors->translate(new QueryException('pgsql', 'select 1', ['SECRET-MARKER-123'], $pdo));

        $this->assertInstanceOf(RuntimeException::class, $unexpected);
        $this->assertNull($unexpected->getPrevious());
        $this->assertMatchesRegularExpression('/^The payroll policy request could not be completed\. Reference: [0-9A-Z]{26}\.$/', $unexpected->getMessage());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === PayrollPolicyDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE
            && array_keys($context) === ['reference', 'sqlstate', 'constraint'] && $context['sqlstate'] === 'XX000' && $context['constraint'] === null);

        $guard = new PDOException('SQLSTATE[P0001]: '.$secret);
        $guard->errorInfo = ['P0001', 7, 'ERROR: '.$secret];
        $refusal = $errors->translate(new QueryException('pgsql', 'update', [], $guard));
        $this->assertInstanceOf(ValidationException::class, $refusal);
        $this->assertStringNotContainsString('SECRET', json_encode($refusal->errors()));

        // API: unknown field names, non-JSON bodies and query parameters get fixed messages.
        $company = Company::query()->create(['company_name' => 'Synthetic PP Safe API', 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        $this->grant($user, $company, AttendancePayrollActionGrant::MANAGE_PAYROLL_POLICY);
        $response = $this->postJson('/api/payroll/policies', ['SECRET_MARKER_FIELD' => 'SECRET-MARKER-123'])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertStringNotContainsString('SECRET', $response->getContent());
        $this->post('/api/payroll/policies', ['calculation_basis' => 'fixed_30'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->getJson('/api/payroll/policies?SECRET_MARKER=1')->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->assertSame(0, PayrollPolicyVersion::query()->where('company_id', $company->id)->count());
    }

    private function publishAt(Company $company, string $month, string $basis = 'calendar_days', bool $round = false): PayrollPolicyVersion
    {
        $draft = $this->registry()->createDraft($company->id, ['effective_from' => $month, 'calculation_basis' => $basis, 'round_net_to_whole_taka' => $round]);

        return $this->registry()->publish($company->id, $draft->id, ['expected_revision' => 1]);
    }

    private function calculatedRun(Company $company, User $user, string $start, string $end, string $state): void
    {
        $periodId = strtoupper((string) Str::ulid());
        DB::table('payroll_periods')->insert(['id' => $periodId, 'company_id' => $company->id, 'period_start' => $start, 'period_end' => $end, 'label' => 'Synthetic', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payroll_runs')->insert([
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id, 'payroll_period_id' => $periodId, 'run_sequence' => 1, 'run_state' => $state,
            'attendance_usage' => 'declares_no_attendance', 'created_by_user_id' => $user->id, 'calculated_by_user_id' => $user->id, 'calculated_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function company(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);

        return [$company, $this->signInFor($company, false)];
    }

    private function grant(User $user, Company $company, string $action): void
    {
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
    }

    private function registry(): PayrollPolicyRegistry
    {
        return app(PayrollPolicyRegistry::class);
    }

    private function refused(callable $work, string $field): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail('A refused payroll policy change was accepted for '.$field.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function expectConflict(callable $work): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail('A stale payroll policy request was accepted.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(PayrollPolicyRegistry::STALE_MESSAGE, $exception->getMessage());
        }
    }

    private function assertRefusedState(callable $work, string $state): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail('The database accepted a refused payroll policy write.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->errorInfo[0] ?? null);
        }
    }
}
