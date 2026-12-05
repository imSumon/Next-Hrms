<?php

namespace Tests\Feature;

use App\Attendance\AttendanceFreshnessCheck;
use App\Attendance\AttendancePeriodReport;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePayrollHandoff;
use App\Models\AttendancePayrollHandoffLine;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Models\RosterSourceDay;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-CALC-LOGIC-03..08: company-scoped single-punch classification (D1-D5).
 * With by_shift_position a working day with exactly one punch is an inferred
 * IN in the first third of the scheduled shift, an inferred OUT in the last
 * third, and unclassified (review) in the middle third, boundaries included.
 * An unclassified punch takes a side only from an independently approved
 * missing-punch time in chronological order, and blocks finalization while it
 * is the current version's evidence; a status correction is refused until then.
 *
 * Synthetic companies only; every test runs in a rolled-back transaction on the
 * PostgreSQL test database. Times are Asia/Dhaka (+06:00). 2026-10-06 is a
 * Tuesday; no company here has a weekly off unless a test adds one.
 */
class SinglePunchClassificationTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    private const DAY = '2026-10-06';

    private const NEXT = '2026-10-07';

    /** S1: treat_as_in keeps the existing behaviour, values and audit payload. */
    public function test_s1_the_default_rule_keeps_a_lone_punch_as_the_arrival(): void
    {
        [$company] = $this->company('Synthetic SP Default', AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $lone = $this->staff($company, 'SP1-1', $general);
        $pair = $this->staff($company, 'SP1-2', $general);
        $late = $this->punch($company, $lone, self::DAY.'T17:05:00+06:00');
        $in = $this->punch($company, $pair, self::DAY.'T07:58:00+06:00');
        $out = $this->punch($company, $pair, self::DAY.'T17:02:00+06:00');

        $single = $this->calc($lone);
        $both = $this->calc($pair);

        $this->assertSame([$late->id, null, 'A', true, 32700, null, null], [$single->selected_in_event_id, $single->selected_out_event_id, $single->status_code, $single->incomplete, $single->late_seconds, $single->single_punch_basis, $single->unclassified_event_id]);
        $this->assertSame([$in->id, $out->id, 'P', null], [$both->selected_in_event_id, $both->selected_out_event_id, $both->status_code, $both->single_punch_basis]);
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $single->id)->where('action_kind', 'attendance_day_calculated')->sole();
        $this->assertArrayNotHasKey('single_punch_basis', $audit->new_value);
    }

    /** S2-S4: day-shift thirds of 08:00-17:00 (11:00 and 14:00), exact boundaries go to review (D3). */
    public function test_s2_to_s4_a_day_shift_lone_punch_is_classified_by_its_third(): void
    {
        [$company] = $this->company('Synthetic SP Thirds');
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $cases = [
            'SP2-1' => ['07:55:00', 'position_in', 0, null],
            'SP2-2' => ['10:59:59', 'position_in', 10799, null],
            'SP2-3' => ['11:00:00', 'unclassified', null, null],
            'SP2-4' => ['12:30:00', 'unclassified', null, null],
            'SP2-5' => ['14:00:00', 'unclassified', null, null],
            'SP2-6' => ['14:00:01', 'position_out', null, 10799],
            'SP2-7' => ['17:05:00', 'position_out', null, 0],
        ];
        foreach ($cases as $code => [$time, $basis, $late, $early]) {
            $employee = $this->staff($company, $code, $general);
            $punch = $this->punch($company, $employee, self::DAY.'T'.$time.'+06:00');
            $version = $this->calc($employee);

            $sides = match ($basis) {
                'position_in' => [$punch->id, null, null],
                'position_out' => [null, $punch->id, null],
                default => [null, null, $punch->id],
            };
            $this->assertSame($sides, [$version->selected_in_event_id, $version->selected_out_event_id, $version->unclassified_event_id], $code);
            $this->assertSame([$basis, 'A', true, $late, $early], [$version->single_punch_basis, $version->status_code, $version->incomplete, $version->late_seconds, $version->early_seconds], $code);
        }
        $detail = $this->getJson('/api/attendance/day-results/'.Employee::query()->where('company_id', $company->id)->where('employee_code', 'SYN-SP2-4')->value('id').'/'.self::DAY)->assertOk();
        $this->assertSame('unclassified', $detail->json('versions.0.single_punch_basis'));
        $this->assertNotNull($detail->json('versions.0.unclassified_event_id'));
    }

    /** S5: missing IN for an OUT-only day and for an unclassified punch; order is enforced. */
    public function test_s5_an_approved_missing_in_recovers_out_only_and_unclassified_days(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Missing In');
        $reviewer = $this->reviewer($company);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $outOnly = $this->staff($company, 'SP5-1', $general);
        $outPunch = $this->punch($company, $outOnly, self::DAY.'T17:05:00+06:00');
        $before = $this->calc($outOnly);

        $this->requestMissing($outOnly, 'in', '17:30:00')->assertUnprocessable()->assertJsonValidationErrors(['requested_event_at']);
        $request = $this->requestMissing($outOnly, 'in', '07:55:00')->assertCreated()->json('id');
        $this->assertSame($before->id, $this->current($outOnly)->id, 'Submission alone changes nothing.');
        $this->approve($reviewer, $operator, $company, $request);

        $after = $this->current($outOnly);
        $this->assertSame(['missing_punch', 'P', false, 'position_out', null, $outPunch->id, $request, 0, $before->id], [$after->generation_kind, $after->status_code, $after->incomplete, $after->single_punch_basis, $after->selected_in_event_id, $after->selected_out_event_id, $after->override_in_request_id, $after->late_seconds, $after->previous_version_id]);
        $this->assertSame(['position_out', 'A'], [$before->fresh()->single_punch_basis, $before->fresh()->status_code]);

        $unclassified = $this->staff($company, 'SP5-2', $general);
        $midday = $this->punch($company, $unclassified, self::DAY.'T12:30:00+06:00');
        $this->calc($unclassified);
        $this->requestMissing($unclassified, 'in', '12:45:00')->assertUnprocessable()->assertJsonValidationErrors(['requested_event_at']);
        $this->requestMissing($unclassified, 'in', '12:30:00')->assertUnprocessable()->assertJsonValidationErrors(['requested_event_at']);
        $this->approve($reviewer, $operator, $company, $this->requestMissing($unclassified, 'in', '08:10:00')->assertCreated()->json('id'));

        $resolved = $this->current($unclassified);
        $this->assertSame(['out_by_approved_in', null, $midday->id, null, 'P', 600, 16200], [$resolved->single_punch_basis, $resolved->selected_in_event_id, $resolved->selected_out_event_id, $resolved->unclassified_event_id, $resolved->status_code, $resolved->late_seconds, $resolved->early_seconds]);
        $this->assertSame([], app(AttendancePeriodReport::class)->build($company->id, self::DAY, self::DAY)['unclassified_punches']);
    }

    /** S6: missing OUT for an IN-only day and for an unclassified punch. */
    public function test_s6_an_approved_missing_out_recovers_in_only_and_unclassified_days(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Missing Out');
        $reviewer = $this->reviewer($company);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $inOnly = $this->staff($company, 'SP6-1', $general);
        $inPunch = $this->punch($company, $inOnly, self::DAY.'T07:55:00+06:00');
        $this->calc($inOnly);
        $this->requestMissing($inOnly, 'out', '07:50:00')->assertUnprocessable()->assertJsonValidationErrors(['requested_event_at']);
        $this->approve($reviewer, $operator, $company, $this->requestMissing($inOnly, 'out', '17:10:00')->assertCreated()->json('id'));
        $complete = $this->current($inOnly);
        $this->assertSame(['position_in', $inPunch->id, null, 'P', false], [$complete->single_punch_basis, $complete->selected_in_event_id, $complete->selected_out_event_id, $complete->status_code, $complete->incomplete]);
        $this->assertNotNull($complete->override_out_request_id);

        $unclassified = $this->staff($company, 'SP6-2', $general);
        $midday = $this->punch($company, $unclassified, self::DAY.'T12:30:00+06:00');
        $this->calc($unclassified);
        $this->requestMissing($unclassified, 'out', '12:00:00')->assertUnprocessable()->assertJsonValidationErrors(['requested_event_at']);
        $this->approve($reviewer, $operator, $company, $this->requestMissing($unclassified, 'out', '16:00:00')->assertCreated()->json('id'));
        $resolved = $this->current($unclassified);
        $this->assertSame(['in_by_approved_out', $midday->id, null, null, 'P', 3600], [$resolved->single_punch_basis, $resolved->selected_in_event_id, $resolved->selected_out_event_id, $resolved->unclassified_event_id, $resolved->status_code, $resolved->early_seconds]);
    }

    /** S7: night 19:00-03:00 (thirds 21:40 and 00:20); the next-morning punch belongs to the start date. */
    public function test_s7_overnight_lone_punches_are_classified_on_the_start_date(): void
    {
        [$company] = $this->company('Synthetic SP Night');
        $night = $this->shift($company, 'Night', '19:00', '03:00', true, 120, 120);
        $cases = [
            'SP7-1' => [self::DAY.'T18:55:00+06:00', 'position_in'],
            'SP7-2' => [self::NEXT.'T02:58:00+06:00', 'position_out'],
            'SP7-3' => [self::DAY.'T23:30:00+06:00', 'unclassified'],
        ];
        foreach ($cases as $code => [$at, $basis]) {
            $employee = $this->staff($company, $code, $night);
            $this->punch($company, $employee, $at);
            $this->assertSame($basis, $this->calc($employee)->single_punch_basis, $code);
        }
    }

    /** S8: security day 07:00-19:00 (thirds 11:00 and 15:00) and security night 19:00-07:00. */
    public function test_s8_security_twelve_hour_boundaries(): void
    {
        [$company] = $this->company('Synthetic SP Security');
        $day = $this->shift($company, 'Security Day', '07:00', '19:00', false, 30, 120);
        $night = $this->shift($company, 'Security Night', '19:00', '07:00', true, 30, 120);
        foreach (['SP8-1' => ['10:59:00', 'position_in'], 'SP8-2' => ['11:00:00', 'unclassified'], 'SP8-3' => ['15:00:00', 'unclassified'], 'SP8-4' => ['15:01:00', 'position_out']] as $code => [$time, $basis]) {
            $employee = $this->staff($company, $code, $day);
            $this->punch($company, $employee, self::DAY.'T'.$time.'+06:00');
            $this->assertSame($basis, $this->calc($employee)->single_punch_basis, $code);
        }
        $guard = $this->staff($company, 'SP8-5', $night);
        $this->punch($company, $guard, self::NEXT.'T07:08:00+06:00');
        $this->assertSame('position_out', $this->calc($guard)->single_punch_basis);
    }

    /** S9: weekly offs and holidays keep the existing worked detection and are never classified. */
    public function test_s9_weekly_off_and_holiday_days_are_unchanged(): void
    {
        [$company] = $this->company('Synthetic SP Non Working');
        AttendanceWeeklyOffRule::query()->create(['company_id' => $company->id, 'weekday' => Carbon::parse('2026-10-09')->dayOfWeek, 'effective_from' => '2026-01-01']);
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-10-08', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $workedOff = $this->staff($company, 'SP9-1', $general);
        $restedOff = $this->staff($company, 'SP9-2', $general);
        $workedHoliday = $this->staff($company, 'SP9-3', $general);
        $offPunch = $this->punch($company, $workedOff, '2026-10-09T12:30:00+06:00');
        $this->punch($company, $workedHoliday, '2026-10-08T12:30:00+06:00');

        $off = $this->calc($workedOff, '2026-10-09');
        $rest = $this->calc($restedOff, '2026-10-09');
        $holiday = $this->calc($workedHoliday, '2026-10-08');

        $this->assertSame(['weekly_off', 'OW', $offPunch->id, null, null], [$off->day_kind, $off->status_code, $off->selected_in_event_id, $off->single_punch_basis, $off->unclassified_event_id]);
        $this->assertSame(['weekly_off', 'O', null], [$rest->day_kind, $rest->status_code, $rest->single_punch_basis]);
        $this->assertSame(['holiday', 'HW', null], [$holiday->day_kind, $holiday->status_code, $holiday->single_punch_basis]);
    }

    /** S10 (D4): approved full-day leave keeps the existing selection. */
    public function test_s10_approved_leave_is_not_classified(): void
    {
        $f = $this->fixture('Synthetic SP Leave', '10', 1, ['policy' => ['single_punch_rule' => AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION, 'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $this->actAs($f['employee_user'], $f['company']);
        $leave = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07', 'day_portion' => 'full'])->assertCreated()->json('id');
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($leave, 'approved')->assertOk();
        $operator = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);
        $this->actAs($operator, $f['company']);
        $punch = $this->punch($f['company'], $f['employee'], '2026-09-07T17:05:00+06:00');

        $version = $this->calc($f['employee'], '2026-09-07');

        $this->assertSame(['LV', 'full', $punch->id, null, null], [$version->status_code, $version->leave_portion, $version->selected_in_event_id, $version->single_punch_basis, $version->unclassified_event_id]);
    }

    /** S11: imported legacy roster windows keep the existing selection. */
    public function test_s11_legacy_roster_windows_are_not_classified(): void
    {
        [$company] = $this->company('Synthetic SP Legacy', AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION, 'margin_first_and_last', 'roster');
        $shiftId = $this->shift($company, 'Legacy day', '08:00', '17:00');
        $employee = $this->employee($company, 'SP11-1');
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'roster', 'roster_work_date' => self::DAY, 'source_system' => 'synthetic_attendance_test']);
        RosterSourceDay::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $shiftId,
            'work_date' => self::DAY,
            'source_day_code' => 'W',
            'always_present' => false,
            'source_roster_flag' => 'No',
            'window_starts_at' => Carbon::parse(self::DAY.'T06:30:00+06:00')->utc(),
            'window_ends_at' => Carbon::parse(self::NEXT.'T06:00:00+06:00')->utc(),
            'shift_starts_at' => Carbon::parse(self::DAY.'T08:00:00+06:00')->utc(),
            'shift_ends_at' => Carbon::parse(self::DAY.'T17:00:00+06:00')->utc(),
            'absent_after_at' => Carbon::parse(self::DAY.'T10:00:00+06:00')->utc(),
            'source_system' => 'synthetic_attendance_test',
            'source_key' => 'Synthetic SP Legacy',
            'source_catalog_key' => 'synthetic',
            'source_employee_key' => 'SYN-SP11-1',
            'source_shift_key' => 'synthetic',
        ]);
        $punch = $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');

        $version = $this->calc($employee);

        $this->assertSame([$punch->id, null, 'A', null, null], [$version->selected_in_event_id, $version->selected_out_event_id, $version->status_code, $version->single_punch_basis, $version->unclassified_event_id]);
    }

    /** S12: the rule is per company, and evidence cannot reference another company's punch. */
    public function test_s12_rules_and_evidence_stay_inside_their_company(): void
    {
        [$first] = $this->company('Synthetic SP Isolation A');
        $firstShift = $this->shift($first, 'General', '08:00', '17:00');
        $firstEmployee = $this->staff($first, 'SP12A-1', $firstShift);
        $foreignPunch = $this->punch($first, $firstEmployee, self::DAY.'T17:05:00+06:00');
        $this->assertSame('position_out', $this->calc($firstEmployee)->single_punch_basis);

        [$second] = $this->company('Synthetic SP Isolation B', AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN);
        $secondShift = $this->shift($second, 'General', '08:00', '17:00');
        $secondEmployee = $this->staff($second, 'SP12B-1', $secondShift);
        $ownPunch = $this->punch($second, $secondEmployee, self::DAY.'T17:05:00+06:00');
        $version = $this->calc($secondEmployee);
        $this->assertSame([$ownPunch->id, null], [$version->selected_in_event_id, $version->single_punch_basis]);
        $this->assertSame(AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION, AttendancePolicy::query()->where('company_id', $first->id)->value('single_punch_rule'));

        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->insert($this->rawCopy($version, ['selected_in_event_id' => null, 'late_seconds' => null, 'unclassified_event_id' => $foreignPunch->id, 'single_punch_basis' => 'unclassified'])), '23503');
    }

    /** S13: independent review, review grant, and the setup grant for the rule. */
    public function test_s13_review_is_independent_and_needs_its_grants(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Permissions');
        AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, 'authorized_at' => now()]);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SP13-1', $general);
        $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $this->calc($employee);
        $request = $this->requestMissing($employee, 'in', '07:55:00')->assertCreated()->json('id');

        $this->decideMissing($request)->assertUnprocessable()->assertJsonValidationErrors(['request_id']);
        $writer = $this->member($company);
        PunchRecordingWriter::query()->insert(['user_id' => $writer->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        $this->actAs($writer, $company);
        $this->decideMissing($request)->assertForbidden();
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload() + ['single_punch_rule' => AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN])->assertForbidden();
        $this->assertSame(AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION, AttendancePolicy::query()->where('company_id', $company->id)->value('single_punch_rule'));

        $this->approve($this->reviewer($company), $operator, $company, $request);
        $this->assertSame('position_out', $this->current($employee)->single_punch_basis);
    }

    /** S14: switching the rule makes old results stale; recalculation adds a version; history is immutable. */
    public function test_s14_switching_the_rule_is_detected_and_recalculation_keeps_history(): void
    {
        [$company] = $this->company('Synthetic SP Freshness', AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SP14-1', $general);
        $punch = $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $first = $this->calc($employee);

        $this->putJson('/api/attendance/setup/policy', $this->policyPayload() + ['single_punch_rule' => AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION])->assertOk()->assertJsonPath('policy.single_punch_rule', 'by_shift_position');
        $stale = app(AttendanceFreshnessCheck::class)->check($company->id, self::DAY, self::DAY)['stale'];
        $this->assertCount(1, $stale);
        $this->assertContains('Single-punch classification', $stale[0]['changes']);
        $this->assertContains('Selected punches', $stale[0]['changes']);

        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => self::DAY])->assertCreated();
        $second = $this->current($employee);
        $this->assertSame(['position_out', $punch->id, $first->id], [$second->single_punch_basis, $second->selected_out_event_id, $second->previous_version_id]);
        $this->assertSame([$punch->id, null], [$first->fresh()->selected_in_event_id, $first->fresh()->single_punch_basis]);
        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->where('id', $first->id)->update(['single_punch_basis' => 'position_in']), 'P0001');
        $this->assertSame([], app(AttendanceFreshnessCheck::class)->check($company->id, self::DAY, self::DAY)['stale']);
    }

    /**
     * S15 (D1, strict; ATT-CALC-LOGIC-09): an unclassified punch blocks finalization, a
     * status correction is refused while it is unresolved, and an independently approved
     * missing-punch time resolves it so the period can be finalized.
     */
    public function test_s15_an_unclassified_punch_blocks_closing_refuses_corrections_and_is_resolved_by_review(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Closing');
        $reviewer = $this->reviewer($company);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SP15-1', $general);
        $punch = $this->punch($company, $employee, self::DAY.'T12:30:00+06:00');
        $unclassified = $this->calc($employee);
        $period = $this->openPeriod();

        $refused = $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable();
        $this->assertStringContainsString('could not be classified as in or out', implode(' ', $refused->json('errors.period_state')));
        $listed = app(AttendancePeriodReport::class)->build($company->id, self::DAY, self::DAY)['unclassified_punches'];
        $this->assertSame([true, $punch->id], [$listed[0]['blocking'], $listed[0]['unclassified_event_id']]);

        $correction = $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => self::DAY, 'status_code' => 'P', 'reason' => 'Synthetic status decision'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['work_date']);
        $this->assertStringContainsString('approved missing-punch request', (string) $correction->json('errors.work_date.0'));
        $this->assertSame(0, AttendanceCorrection::query()->where('company_id', $company->id)->count());
        $this->assertSame($unclassified->id, $this->current($employee)->id);
        $this->assertSame(1, AttendanceDayResultVersion::query()->where('company_id', $company->id)->count());

        $request = $this->requestMissing($employee, 'in', '08:10:00')->assertCreated()->json('id');
        $this->assertSame($unclassified->id, $this->current($employee)->id, 'Submission alone does not resolve the punch.');
        $this->approve($reviewer, $operator, $company, $request);

        $resolved = $this->current($employee);
        $this->assertSame(['out_by_approved_in', null, $punch->id, $unclassified->id], [$resolved->single_punch_basis, $resolved->unclassified_event_id, $resolved->selected_out_event_id, $resolved->previous_version_id]);
        $this->assertSame([], app(AttendancePeriodReport::class)->build($company->id, self::DAY, self::DAY)['unclassified_punches']);
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $this->assertSame('finalized', DB::table('attendance_periods')->where('id', $period)->value('period_state'));
    }

    /** A status correction on a classified single-punch day stays allowed and copies the evidence. */
    public function test_a_status_correction_on_a_classified_day_is_allowed_and_copies_the_evidence(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Correction');
        $reviewer = $this->reviewer($company);
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SP15-2', $general);
        $punch = $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $source = $this->calc($employee);

        $correction = $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => self::DAY, 'status_code' => 'P', 'reason' => 'Synthetic status decision'])->assertCreated()->json('id');
        $this->actAs($reviewer, $company);
        $this->postJson('/api/attendance/corrections/'.$correction.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actAs($operator, $company);

        $corrected = $this->current($employee);
        $this->assertSame(['correction', 'P', 'position_out', $punch->id, null, null, $source->id], [$corrected->generation_kind, $corrected->status_code, $corrected->single_punch_basis, $corrected->selected_out_event_id, $corrected->selected_in_event_id, $corrected->unclassified_event_id, $corrected->previous_version_id]);
        $this->assertSame(['position_out', 'A'], [$source->fresh()->single_punch_basis, $source->fresh()->status_code]);
    }

    /** S16: an OUT-only day reaches the payroll handoff as incomplete without invented lateness. */
    public function test_s16_the_payroll_handoff_carries_no_invented_lateness(): void
    {
        [$company] = $this->company('Synthetic SP Payroll');
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SP16-1', $general);
        $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $this->calc($employee);
        $period = $this->openPeriod();
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();

        $handoff = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');

        $line = AttendancePayrollHandoffLine::query()->where('attendance_payroll_handoff_id', $handoff)->sole();
        $this->assertSame([AttendancePeriodReport::CLASS_INCOMPLETE, 'A', 0], [$line->day_class, $line->status_code, (int) ($line->late_seconds ?? 0)]);
        $this->assertSame(0, (int) AttendancePayrollHandoff::query()->whereKey($handoff)->value('late_seconds_total'));
    }

    /** S17: a draft roster entry never takes part; a published one decides the shift that is split into thirds. */
    public function test_s17_only_published_roster_entries_decide_the_shift(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Roster');
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $night = $this->shift($company, 'Night', '19:00', '03:00', true, 120, 120);
        $employee = $this->staff($company, 'SP17-1', $general);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $night, 'candidate_kind' => 'roster', 'roster_work_date' => self::DAY, 'roster_entry_kind' => 'shift', 'roster_state' => 'draft']);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $night, 'candidate_kind' => 'roster', 'roster_work_date' => self::NEXT, 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => $operator->id, 'published_at' => now()]);
        $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $this->punch($company, $employee, self::NEXT.'T18:55:00+06:00');

        $this->assertSame('position_out', $this->calc($employee, self::DAY)->single_punch_basis, 'The draft night entry is ignored; General decides.');
        $this->assertSame('position_in', $this->calc($employee, self::NEXT)->single_punch_basis, 'The published night entry decides.');
    }

    /** S18: a punch inside two dates' windows is still refused before any classification. */
    public function test_s18_the_overlapping_window_refusal_is_unchanged(): void
    {
        [$company, $operator] = $this->company('Synthetic SP Overlap');
        $day = $this->shift($company, 'Security Day', '07:00', '19:00', false, 30, 120);
        $night = $this->shift($company, 'Security Night', '19:00', '07:00', true, 30, 120);
        $guard = $this->staff($company, 'SP18-1', $night);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $guard->id, 'shift_id' => $day, 'candidate_kind' => 'roster', 'roster_work_date' => self::NEXT, 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => $operator->id, 'published_at' => now()]);
        $this->punch($company, $guard, self::NEXT.'T07:08:00+06:00');

        foreach ([self::DAY, self::NEXT] as $date) {
            $this->postJson('/api/attendance/day-results', ['employee_id' => $guard->id, 'work_date' => $date])->assertUnprocessable()->assertJsonValidationErrors(['punch_window']);
        }
        $this->assertSame(0, AttendanceDayResult::query()->where('company_id', $company->id)->count());
    }

    /** Stage 1 contract (D5): validation, keep-on-omit, setup response and audit. */
    public function test_the_policy_setting_is_validated_kept_when_omitted_and_audited(): void
    {
        [$company] = $this->company('Synthetic SP Setting', AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN);
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('policy.single_punch_rule', 'treat_as_in');
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload() + ['single_punch_rule' => 'always_out'])->assertUnprocessable()->assertJsonValidationErrors(['single_punch_rule']);
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload() + ['single_punch_rule' => null])->assertUnprocessable()->assertJsonValidationErrors(['single_punch_rule']);

        // Audit times are stored to the second, so both saves may share one acted_at; the
        // records are asserted directly instead of by "latest".
        $updates = fn (): array => AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->get()->map(fn (AuditEvent $event): array => $event->new_value)->all();
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload() + ['single_punch_rule' => 'by_shift_position'])->assertOk()->assertJsonPath('policy.single_punch_rule', 'by_shift_position');
        $this->assertSame([['single_punch_rule' => 'by_shift_position']], $updates());

        $this->putJson('/api/attendance/setup/policy', ['grace_seconds' => 600] + $this->policyPayload())->assertOk()->assertJsonPath('policy.single_punch_rule', 'by_shift_position');
        $this->assertSame('by_shift_position', AttendancePolicy::query()->where('company_id', $company->id)->value('single_punch_rule'));
        $this->assertEqualsCanonicalizing([['single_punch_rule' => 'by_shift_position'], ['grace_seconds' => 600]], $updates(), 'The omitted rule is neither changed nor audited.');
    }

    /** ATT-CALC-LOGIC-08: the dashboard counts an unclassified day as incomplete, not absent. */
    public function test_the_dashboard_counts_an_unclassified_day_as_incomplete(): void
    {
        [$company] = $this->company('Synthetic SP Dashboard');
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $unclassified = $this->staff($company, 'SPD-1', $general);
        $outOnly = $this->staff($company, 'SPD-2', $general);
        $absent = $this->staff($company, 'SPD-3', $general);
        $this->punch($company, $unclassified, self::DAY.'T12:30:00+06:00');
        $this->punch($company, $outOnly, self::DAY.'T17:05:00+06:00');
        foreach ([$unclassified, $outOnly, $absent] as $employee) {
            $this->calc($employee);
        }

        $day = $this->getJson('/api/attendance/dashboard?date='.self::DAY)->assertOk()->json('day');

        $this->assertSame([2, 1, 0], [$day['incomplete'], $day['calculated_absent'], $day['present']]);
    }

    /** The database keeps the basis, the unclassified punch and the sides consistent. */
    public function test_the_database_keeps_classification_evidence_consistent(): void
    {
        [$company] = $this->company('Synthetic SP Constraints');
        $general = $this->shift($company, 'General', '08:00', '17:00');
        $employee = $this->staff($company, 'SPC-1', $general);
        $this->punch($company, $employee, self::DAY.'T17:05:00+06:00');
        $version = $this->calc($employee);
        $this->assertSame('position_out', $version->single_punch_basis);

        $insert = fn (array $overrides) => fn () => DB::table('attendance_day_result_versions')->insert($this->rawCopy($version, $overrides));
        $this->assertRefused($insert(['single_punch_basis' => 'sideways']), '23514');
        $this->assertRefused($insert(['single_punch_basis' => 'unclassified']), '23514');
        $this->assertRefused($insert(['single_punch_basis' => 'position_in']), '23514');
        $this->assertRefused($insert(['unclassified_event_id' => $version->selected_out_event_id, 'single_punch_basis' => 'unclassified']), '23514');
        $this->assertRefused($insert(['single_punch_basis' => 'out_by_approved_in']), '23514');
        $this->assertSame(1, AttendanceDayResultVersion::query()->where('company_id', $company->id)->count());
    }

    /**
     * A company with a policy, its operator (setup, roster, finalize and handoff grants; punch writer).
     *
     * @return array{0: Company, 1: User}
     */
    private function company(string $name, string $rule = AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION, string $selection = 'first_and_last', string $winner = 'hybrid'): array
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
            'shift_winner' => $winner,
            'punch_selection' => $selection,
            'grace_seconds' => 300,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => 'status_code',
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
            'holiday_status_code' => 'H',
            'holiday_attended_status_code' => 'HW',
            'missing_punch_requests' => true,
            'single_punch_rule' => $rule,
        ] + ($selection === 'margin_first_and_last' ? ['working_day_code' => 'W', 'non_working_day_code' => 'X'] : []));

        return [$company, $operator];
    }

    /** An independent reviewer: review grant and punch writer (to decide corrections). */
    private function reviewer(Company $company): User
    {
        $reviewer = User::query()->create(['name' => 'Synthetic Reviewer', 'email' => 'sp-reviewer-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $reviewer->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $reviewer->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, 'authorized_at' => now()]);
        $this->grantCorrectionDecision($company, $reviewer);
        PunchRecordingWriter::query()->insert(['user_id' => $reviewer->id, 'company_id' => $company->id, 'authorized_at' => now()]);

        return $reviewer;
    }

    private function shift(Company $company, string $name, string $start, string $end, bool $crosses = false, ?int $before = null, ?int $after = null): string
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create([
            'company_id' => $company->id,
            'shift_id' => $shift->id,
            'start_time' => $start,
            'end_time' => $end,
            'crosses_midnight' => $crosses,
            'effective_from' => '2026-01-01',
            'punch_before_start_minutes' => $before,
            'punch_after_end_minutes' => $after,
        ]);

        return $shift->id;
    }

    /** An employee with an undated default shift. Card codes are unique across companies. */
    private function staff(Company $company, string $code, string $shiftId): Employee
    {
        $employee = $this->employee($company, $code);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'default']);

        return $employee;
    }

    private function punch(Company $company, Employee $employee, string $eventAt): PunchEvent
    {
        return app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic single punch test',
            'event_at' => $eventAt,
        ]);
    }

    private function calc(Employee $employee, string $workDate = self::DAY): AttendanceDayResultVersion
    {
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated();

        return $this->current($employee, $workDate);
    }

    private function current(Employee $employee, string $workDate = self::DAY): AttendanceDayResultVersion
    {
        $pointer = AttendanceDayResult::query()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->whereDate('work_date', $workDate)->sole();

        return AttendanceDayResultVersion::query()->findOrFail($pointer->current_version_id);
    }

    private function requestMissing(Employee $employee, string $side, string $localTime): TestResponse
    {
        return $this->postJson('/api/attendance/missing-punch-requests', [
            'employee_id' => $employee->id,
            'work_date' => self::DAY,
            'punch_side' => $side,
            'requested_event_at' => self::DAY.'T'.$localTime.'+06:00',
            'reason' => 'Synthetic device outage',
        ]);
    }

    private function decideMissing(string $requestId): TestResponse
    {
        return $this->postJson('/api/attendance/missing-punch-requests/'.$requestId.'/decision', ['decision' => 'approved']);
    }

    /** Approve as the reviewer, then continue as the operator. */
    private function approve(User $reviewer, User $operator, Company $company, string $requestId): void
    {
        $this->actAs($reviewer, $company);
        $this->decideMissing($requestId)->assertOk()->assertJsonPath('request_state', 'applied');
        $this->actAs($operator, $company);
    }

    private function openPeriod(): string
    {
        return $this->postJson('/api/attendance/periods', ['period_start' => self::DAY, 'period_end' => self::DAY])->assertCreated()->json('period.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function policyPayload(): array
    {
        return ['timezone' => 'Asia/Dhaka', 'grace_seconds' => 300, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'holiday_status_code' => 'H', 'holiday_attended_status_code' => 'HW'];
    }

    /**
     * A raw copy of a stored version with a new id, for database-constraint checks only.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function rawCopy(AttendanceDayResultVersion $version, array $overrides): array
    {
        $row = (array) DB::table('attendance_day_result_versions')->where('id', $version->id)->first();

        return array_merge($row, ['id' => strtoupper((string) Str::ulid())], $overrides);
    }
}
