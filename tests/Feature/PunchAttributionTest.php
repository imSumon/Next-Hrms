<?php

namespace Tests\Feature;

use App\Attendance\AttendanceFreshnessCheck;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchAttribution;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-CALC-UAT-09 (P1-P3): audited punch attribution, modelled on UAT-ATL
 * ATL-1020. A guard on the default Security Night (19:00-07:00, margins
 * 30/120) is rostered on Security Day (07:00-19:00, margins 30/120) the next
 * day; the 07:08 handover punch lies in both windows (night to 09:00, day from
 * 06:30), so both dates are refused until an independent reviewer approves
 * which date the punch belongs to. Punch events are never changed; the other
 * date's missing side needs its own evidenced missing-punch request (P3).
 *
 * Synthetic companies only; every test runs in a rolled-back transaction.
 */
class PunchAttributionTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    private const NIGHT = '2026-10-06';

    private const DAY = '2026-10-07';

    public function test_an_overlapping_punch_refuses_both_dates_and_is_listed_with_its_candidate_dates(): void
    {
        [$company] = $this->company('Synthetic PA Detection');
        ['guard' => $guard, 'shared' => $shared] = $this->handover($company, 'PA1');

        foreach ([self::NIGHT, self::DAY] as $date) {
            $this->postJson('/api/attendance/day-results', ['employee_id' => $guard->id, 'work_date' => $date])->assertUnprocessable()->assertJsonValidationErrors(['punch_window']);
        }
        $rows = $this->getJson('/api/attendance/punch-attributions/overlaps?from='.self::NIGHT.'&to='.self::DAY)->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame([$shared->id, $guard->id, self::NIGHT, self::DAY, null], [$rows[0]['punch_event_id'], $rows[0]['employee_id'], $rows[0]['earlier_work_date'], $rows[0]['later_work_date'], $rows[0]['attribution']]);
        $this->assertSame(0, AttendanceDayResult::query()->where('company_id', $company->id)->count());
    }

    public function test_requests_are_validated_and_one_open_or_approved_attribution_per_punch_is_allowed(): void
    {
        [$company] = $this->company('Synthetic PA Validation');
        ['shared' => $shared, 'nightIn' => $nightIn] = $this->handover($company, 'PA2');
        [$other] = $this->company('Synthetic PA Validation Other');
        $this->actAs($this->operatorOf($company), $company);

        $this->submit($shared, '2026-10-08')->assertUnprocessable()->assertJsonValidationErrors(['selected_work_date']);
        $this->submit($nightIn, self::NIGHT)->assertUnprocessable()->assertJsonValidationErrors(['punch_event_id']);
        $this->submit($shared, self::NIGHT, ['evidence' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['evidence']);
        foreach (['company_id' => $other->id, 'employee_id' => $shared->identity->employee_id, 'earlier_work_date' => self::NIGHT, 'state' => 'approved'] as $field => $value) {
            $this->submit($shared, self::NIGHT, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $created = $this->submit($shared, self::NIGHT)->assertCreated();
        $this->assertSame(['submitted', self::NIGHT, self::DAY, self::NIGHT], [$created->json('state'), $created->json('earlier_work_date'), $created->json('later_work_date'), $created->json('selected_work_date')]);
        $this->submit($shared, self::DAY)->assertUnprocessable()->assertJsonValidationErrors(['punch_event_id']);
        $this->assertSame(1, AttendancePunchAttribution::query()->where('company_id', $company->id)->count());
        $this->assertTrue(AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $created->json('id'))->where('action_kind', AuditEvent::ACTION_PUNCH_ATTRIBUTION_SUBMITTED)->exists());
    }

    public function test_review_is_independent_needs_its_own_grant_and_decisions_are_final(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Review');
        AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_PUNCH_ATTRIBUTION, 'authorized_at' => now()]);
        ['shared' => $shared] = $this->handover($company, 'PA3');
        $id = $this->submit($shared, self::NIGHT)->assertCreated()->json('id');

        $this->decide($id, 'approved')->assertUnprocessable()->assertJsonValidationErrors(['attribution_id']);
        $this->assertTrue(AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $id)->where('action_kind', AuditEvent::ACTION_PUNCH_ATTRIBUTION_SELF_REVIEW_REFUSED)->exists());
        $missingPunchReviewer = $this->member($company);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $missingPunchReviewer->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, 'authorized_at' => now()]);
        $this->actAs($missingPunchReviewer, $company);
        $this->decide($id, 'approved')->assertForbidden();

        $this->actAs($this->attributionReviewer($company), $company);
        $this->decide($id, 'approved')->assertOk()->assertJsonPath('state', 'approved');
        $this->decide($id, 'rejected')->assertUnprocessable()->assertJsonValidationErrors(['attribution_id']);
        $this->assertSame('approved', AttendancePunchAttribution::query()->find($id)->state);
        $this->assertRefused(fn () => DB::table('attendance_punch_attributions')->where('id', $id)->update(['selected_work_date' => self::DAY]), 'P0001');
        $this->assertRefused(fn () => DB::table('attendance_punch_attributions')->where('id', $id)->delete(), 'P0001');
        $this->actAs($operator, $company);
        $this->submit($shared, self::DAY)->assertUnprocessable()->assertJsonValidationErrors(['punch_event_id']);
    }

    public function test_a_rejected_request_leaves_both_dates_refused_and_stays_in_history(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Rejection');
        ['guard' => $guard, 'shared' => $shared] = $this->handover($company, 'PA4');
        $first = $this->submit($shared, self::NIGHT)->assertCreated()->json('id');
        $this->actAs($this->attributionReviewer($company), $company);
        $this->decide($first, 'rejected')->assertOk()->assertJsonPath('state', 'rejected');
        $this->actAs($operator, $company);

        foreach ([self::NIGHT, self::DAY] as $date) {
            $this->postJson('/api/attendance/day-results', ['employee_id' => $guard->id, 'work_date' => $date])->assertUnprocessable()->assertJsonValidationErrors(['punch_window']);
        }
        $this->submit($shared, self::DAY)->assertCreated();
        $this->assertSame(['rejected', 'submitted'], AttendancePunchAttribution::query()->where('company_id', $company->id)->orderBy('requested_at')->orderBy('id')->pluck('state')->sort()->values()->all());
    }

    /** The shared punch belongs to the night: the night is complete; the day keeps only its 19:08 punch (P3). */
    public function test_attributing_the_shared_punch_to_the_night_leaves_the_day_missing_its_arrival(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Night');
        ['guard' => $guard, 'shared' => $shared, 'nightIn' => $nightIn, 'dayOut' => $dayOut] = $this->handover($company, 'PA5');
        $punches = PunchEvent::query()->where('company_id', $company->id)->orderBy('id')->get()->map(fn (PunchEvent $event): string => $event->id.'|'.$event->event_at->toIso8601String())->all();
        $this->approveAttribution($company, $operator, $shared, self::NIGHT);

        $night = $this->calc($guard, self::NIGHT);
        $day = $this->calc($guard, self::DAY);

        $this->assertSame(['P', $nightIn->id, $shared->id, false], [$night->status_code, $night->selected_in_event_id, $night->selected_out_event_id, $night->incomplete]);
        $this->assertSame(['A', null, $dayOut->id, 'position_out', true], [$day->status_code, $day->selected_in_event_id, $day->selected_out_event_id, $day->single_punch_basis, $day->incomplete]);
        $this->assertNotContains($shared->id, [$day->selected_in_event_id, $day->selected_out_event_id, $day->unclassified_event_id], 'The shared punch counts for one date only.');
        $this->assertSame($punches, PunchEvent::query()->where('company_id', $company->id)->orderBy('id')->get()->map(fn (PunchEvent $event): string => $event->id.'|'.$event->event_at->toIso8601String())->all());

        // P3: the day's arrival needs its own evidenced, independently approved missing-punch time.
        $request = $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $guard->id, 'work_date' => self::DAY, 'punch_side' => 'in', 'requested_event_at' => self::DAY.'T07:00:00+06:00', 'reason' => 'Handover log signed by the shift supervisor'])->assertCreated()->json('id');
        $this->actAs($this->missingPunchReviewer($company), $company);
        $this->postJson('/api/attendance/missing-punch-requests/'.$request.'/decision', ['decision' => 'approved'])->assertOk();
        $recovered = $this->current($guard, self::DAY);
        $this->assertSame(['P', 'position_out', $day->id], [$recovered->status_code, $recovered->single_punch_basis, $recovered->previous_version_id]);
    }

    /** The shared punch belongs to the day: the day is complete (8 minutes late); the night keeps only 18:49. */
    public function test_attributing_the_shared_punch_to_the_day_leaves_the_night_missing_its_departure(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Day');
        ['guard' => $guard, 'shared' => $shared, 'nightIn' => $nightIn, 'dayOut' => $dayOut] = $this->handover($company, 'PA6');
        $this->approveAttribution($company, $operator, $shared, self::DAY);

        $night = $this->calc($guard, self::NIGHT);
        $day = $this->calc($guard, self::DAY);

        $this->assertSame(['A', $nightIn->id, null, 'position_in'], [$night->status_code, $night->selected_in_event_id, $night->selected_out_event_id, $night->single_punch_basis]);
        $this->assertSame(['P', $shared->id, $dayOut->id, 480], [$day->status_code, $day->selected_in_event_id, $day->selected_out_event_id, $day->late_seconds]);
        $overlaps = $this->getJson('/api/attendance/punch-attributions/overlaps?from='.self::NIGHT.'&to='.self::DAY)->assertOk()->json('data');
        $this->assertSame(['approved', self::DAY], [$overlaps[0]['attribution']['state'], $overlaps[0]['attribution']['selected_work_date']]);
    }

    /** A day calculated before the overlap appeared becomes unevaluable, then stale after approval; recalculation adds a version. */
    public function test_an_existing_result_is_stale_after_approval_and_history_is_kept(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Freshness');
        ['guard' => $guard, 'shared' => $shared, 'dayShift' => $dayShift] = $this->handover($company, 'PA7', false);
        $before = $this->calc($guard, self::NIGHT);
        $this->assertSame([$shared->id, 'P'], [$before->selected_out_event_id, $before->status_code]);
        $this->publish($company, $operator, $guard, $dayShift, self::DAY);

        $this->assertSame([self::NIGHT], array_column(app(AttendanceFreshnessCheck::class)->check($company->id, self::NIGHT, self::NIGHT)['unevaluable'], 'work_date'));
        $this->approveAttribution($company, $operator, $shared, self::DAY);
        $stale = app(AttendanceFreshnessCheck::class)->check($company->id, self::NIGHT, self::NIGHT)['stale'];
        $this->assertSame(self::NIGHT, $stale[0]['work_date']);
        $this->assertContains('Selected punches', $stale[0]['changes']);

        $this->postJson('/api/attendance/day-results', ['employee_id' => $guard->id, 'work_date' => self::NIGHT])->assertCreated();
        $after = $this->current($guard, self::NIGHT);
        $this->assertSame([$before->id, null, 'A'], [$after->previous_version_id, $after->selected_out_event_id, $after->status_code]);
        $this->assertSame($shared->id, $before->fresh()->selected_out_event_id);
        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->where('id', $before->id)->update(['status_code' => 'A']), 'P0001');
    }

    public function test_a_pending_attribution_blocks_finalization_and_a_decided_one_does_not(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Closing');
        ['guard' => $guard, 'shared' => $shared] = $this->handover($company, 'PA8');
        $id = $this->submit($shared, self::NIGHT)->assertCreated()->json('id');
        $period = $this->postJson('/api/attendance/periods', ['period_start' => self::NIGHT, 'period_end' => self::DAY])->assertCreated()->json('period.id');

        $refused = implode(' ', $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()->json('errors.period_state'));
        $this->assertStringContainsString('1 punch attributions are still waiting for an independent decision.', $refused);
        $this->assertStringContainsString('2 expected employee-days have no result.', $refused);

        $this->actAs($this->attributionReviewer($company), $company);
        $this->decide($id, 'approved')->assertOk();
        $this->actAs($operator, $company);
        $this->calc($guard, self::NIGHT);
        $this->calc($guard, self::DAY);
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $this->actAs($this->attributionReviewer($company), $company);
        $this->decide($id, 'rejected')->assertUnprocessable();
    }

    public function test_attributions_stay_inside_the_active_company(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Isolation A');
        ['shared' => $shared] = $this->handover($company, 'PA9');
        $id = $this->submit($shared, self::NIGHT)->assertCreated()->json('id');

        [$other, $otherOperator] = $this->company('Synthetic PA Isolation B');
        $this->getJson('/api/attendance/punch-attributions/overlaps?from='.self::NIGHT.'&to='.self::DAY)->assertOk()->assertJsonPath('data', []);
        $this->submit($shared, self::NIGHT)->assertUnprocessable()->assertJsonValidationErrors(['punch_event_id']);
        $this->actAs($this->attributionReviewer($other), $other);
        $this->decide($id, 'approved')->assertUnprocessable()->assertJsonValidationErrors(['attribution_id']);
        $this->assertSame('submitted', AttendancePunchAttribution::query()->find($id)->state);
        $this->assertSame(0, AttendancePunchAttribution::query()->where('company_id', $other->id)->count());
    }

    /**
     * ATT-CALC-UAT-19: a writer or a review_punch_attribution holder may read the
     * overlaps; only writers submit, only reviewers decide, never their own
     * request; the requester's name is returned with the identifier.
     */
    public function test_reviewers_read_overlaps_without_writer_access_and_see_the_requester(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Read Access');
        ['shared' => $shared] = $this->handover($company, 'PA11');
        $url = '/api/attendance/punch-attributions/overlaps?from='.self::NIGHT.'&to='.self::DAY;

        // Writer only: reads and submits, but cannot decide.
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $id = $this->submit($shared, self::NIGHT)->assertCreated()
            ->assertJsonPath('requested_by_user_id', $operator->id)
            ->assertJsonPath('requested_by_name', $operator->name)
            ->json('id');
        $this->decide($id, 'approved')->assertForbidden();

        // Neither grant: no read.
        $this->actAs($this->member($company), $company);
        $this->getJson($url)->assertForbidden();

        // Reviewer only: reads the request with the requester, cannot submit, range rules still apply.
        $reviewer = $this->attributionReviewer($company);
        $this->actAs($reviewer, $company);
        $row = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame([$shared->id, $id, 'submitted', $operator->id, $operator->name], [$row['punch_event_id'], $row['attribution']['id'], $row['attribution']['state'], $row['attribution']['requested_by_user_id'], $row['attribution']['requested_by_name']]);
        $this->submit($shared, self::DAY)->assertForbidden();
        $this->getJson('/api/attendance/punch-attributions/overlaps?from='.self::DAY.'&to='.self::NIGHT)->assertUnprocessable();
        $this->assertSame(1, AttendancePunchAttribution::query()->where('company_id', $company->id)->count());

        // A reviewer of another company sees nothing of this one.
        [$other] = $this->company('Synthetic PA Read Access Other');
        $this->actAs($this->attributionReviewer($other), $other);
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);

        // A reviewer who also writes still cannot decide their own request.
        $writerReviewer = $this->attributionReviewer($company);
        PunchRecordingWriter::query()->insert(['user_id' => $writerReviewer->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        $this->actAs($writerReviewer, $company);
        $this->getJson($url)->assertOk();
        $this->actAs($reviewer, $company);
        $this->decide($id, 'rejected')->assertOk()->assertJsonPath('state', 'rejected')->assertJsonPath('requested_by_name', $operator->name);
        $this->actAs($writerReviewer, $company);
        $own = $this->submit($shared, self::DAY)->assertCreated()->assertJsonPath('requested_by_name', $writerReviewer->name)->json('id');
        $this->decide($own, 'approved')->assertUnprocessable()->assertJsonValidationErrors(['attribution_id']);
        $this->assertSame('submitted', AttendancePunchAttribution::query()->find($own)->state);
    }

    /** Neighbouring dates keep their own punches; only the two candidate dates are affected. */
    public function test_neighbouring_overnight_dates_are_not_affected(): void
    {
        [$company, $operator] = $this->company('Synthetic PA Neighbours');
        ['guard' => $guard, 'shared' => $shared] = $this->handover($company, 'PA10');
        $earlierIn = $this->punch($company, $guard, '2026-10-05T18:50:00+06:00');
        $earlierOut = $this->punch($company, $guard, self::NIGHT.'T07:06:00+06:00');
        $this->approveAttribution($company, $operator, $shared, self::NIGHT);

        $earlier = $this->calc($guard, '2026-10-05');
        $night = $this->calc($guard, self::NIGHT);

        $this->assertSame([$earlierIn->id, $earlierOut->id, 'P'], [$earlier->selected_in_event_id, $earlier->selected_out_event_id, $earlier->status_code]);
        $this->assertSame($shared->id, $night->selected_out_event_id);
    }

    /**
     * Security Night as the default and Security Day published for the day after,
     * with the 18:49 night arrival, the 07:08 handover and the 19:08 day departure.
     *
     * @return array{guard: Employee, shared: PunchEvent, nightIn: PunchEvent, dayOut: PunchEvent, dayShift: string}
     */
    private function handover(Company $company, string $code, bool $publishDay = true): array
    {
        $operator = $this->operatorOf($company);
        $this->actAs($operator, $company);
        $night = $this->shift($company, 'Security Night', '19:00', '07:00', true, 30, 120);
        $day = $this->shift($company, 'Security Day', '07:00', '19:00', false, 30, 120);
        $guard = $this->employee($company, $code);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $guard->id, 'shift_id' => $night, 'candidate_kind' => 'default']);
        if ($publishDay) {
            $this->publish($company, $operator, $guard, $day, self::DAY);
        }

        return [
            'guard' => $guard,
            'nightIn' => $this->punch($company, $guard, self::NIGHT.'T18:49:00+06:00'),
            'shared' => $this->punch($company, $guard, self::DAY.'T07:08:00+06:00'),
            'dayOut' => $this->punch($company, $guard, self::DAY.'T19:08:00+06:00'),
            'dayShift' => $day,
        ];
    }

    private function publish(Company $company, User $operator, Employee $employee, string $shiftId, string $date): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'roster', 'roster_work_date' => $date, 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => $operator->id, 'published_at' => now()]);
    }

    private function approveAttribution(Company $company, User $operator, PunchEvent $punch, string $date): void
    {
        $this->actAs($operator, $company);
        $id = $this->submit($punch, $date)->assertCreated()->json('id');
        $this->actAs($this->attributionReviewer($company), $company);
        $this->decide($id, 'approved')->assertOk()->assertJsonPath('state', 'approved');
        $this->actAs($operator, $company);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submit(PunchEvent $punch, string $date, array $overrides = []): TestResponse
    {
        return $this->postJson('/api/attendance/punch-attributions', $overrides + [
            'punch_event_id' => $punch->id,
            'selected_work_date' => $date,
            'reason' => 'Security handover punch',
            'evidence' => 'Gate register and supervisor handover sheet',
        ]);
    }

    private function decide(string $id, string $decision): TestResponse
    {
        return $this->postJson('/api/attendance/punch-attributions/'.$id.'/decision', ['decision' => $decision]);
    }

    /**
     * A company with a by_shift_position policy and its operator (setup, roster,
     * finalize and handoff grants; punch writer; no attribution review grant).
     *
     * @return array{0: Company, 1: User}
     */
    private function company(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $operator = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER, AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'hybrid',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 300,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => 'status_code',
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
            'missing_punch_requests' => true,
            'single_punch_rule' => AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION,
        ]);

        return [$company, $operator];
    }

    private function operatorOf(Company $company): User
    {
        return User::query()->whereIn('id', PunchRecordingWriter::query()->where('company_id', $company->id)->select('user_id'))->orderBy('created_at')->firstOrFail();
    }

    private function attributionReviewer(Company $company): User
    {
        return $this->reviewerWith($company, AttendancePayrollActionGrant::REVIEW_PUNCH_ATTRIBUTION);
    }

    private function missingPunchReviewer(Company $company): User
    {
        return $this->reviewerWith($company, AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH);
    }

    private function reviewerWith(Company $company, string $action): User
    {
        $reviewer = User::query()->create(['name' => 'Synthetic Reviewer', 'email' => 'pa-reviewer-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $reviewer->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $reviewer->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);

        return $reviewer;
    }

    private function shift(Company $company, string $name, string $start, string $end, bool $crosses, int $before, int $after): string
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01', 'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after]);

        return $shift->id;
    }

    private function punch(Company $company, Employee $employee, string $eventAt): PunchEvent
    {
        return app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic punch attribution test',
            'event_at' => $eventAt,
        ]);
    }

    private function calc(Employee $employee, string $workDate): AttendanceDayResultVersion
    {
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated();

        return $this->current($employee, $workDate);
    }

    private function current(Employee $employee, string $workDate): AttendanceDayResultVersion
    {
        $pointer = AttendanceDayResult::query()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereDate('work_date', $workDate)->sole();

        return AttendanceDayResultVersion::query()->findOrFail($pointer->current_version_id);
    }
}
