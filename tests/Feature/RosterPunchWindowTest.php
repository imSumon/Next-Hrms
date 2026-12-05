<?php

namespace Tests\Feature;

use App\Attendance\AttendanceBatchCalculation;
use App\Attendance\AttendanceFreshnessCheck;
use App\Attendance\AttendanceRecalculation;
use App\Models\AttendanceDayResult;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Models\RosterSourceDay;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-ROSTER-01 Slice D: optional punch margins on shift versions. Unset
 * margins keep the original window; a punch shared by two days is refused.
 */
class RosterPunchWindowTest extends EmployeeDatabaseTestCase
{
    public function test_overnight_margins_capture_early_and_late_punches_while_unset_margins_keep_the_old_window(): void
    {
        $company = $this->company('Synthetic Window Night');
        $withMargins = $this->employee($company, 'WN-1');
        $withoutMargins = $this->employee($company, 'WN-2');
        $marginNight = $this->shiftViaApi('Night margins', '22:00', '06:00', true, 30, 60);
        $plainNight = $this->shiftViaApi('Night plain', '22:00', '06:00', true, null, null);
        $this->assign($company, $withMargins, $marginNight);
        $this->assign($company, $withoutMargins, $plainNight);
        foreach ([$withMargins, $withoutMargins] as $employee) {
            $this->punch($company, $employee, '2026-09-02T21:45:00+06:00');
            $this->punch($company, $employee, '2026-09-03T06:40:00+06:00');
        }

        $captured = $this->calculate($withMargins, '2026-09-02');
        $original = $this->calculate($withoutMargins, '2026-09-02');

        $this->assertSame(['P', false, 0, 0], [$captured['status_code'], $captured['incomplete'], $captured['late_seconds'], $captured['early_seconds']]);
        $this->assertTrue($original['incomplete']);
        $this->assertNull($original['selected_in_event_id']);
    }

    public function test_day_margins_narrow_the_window_to_the_configured_span(): void
    {
        $company = $this->company('Synthetic Window Day');
        $employee = $this->employee($company, 'WD-1');
        $day = $this->shiftViaApi('Day margins', '09:00', '18:00', false, 60, 60);
        $this->assign($company, $employee, $day);
        $this->punch($company, $employee, '2026-09-02T06:30:00+06:00');
        $this->punch($company, $employee, '2026-09-02T08:45:00+06:00');
        $this->punch($company, $employee, '2026-09-02T18:30:00+06:00');
        $this->punch($company, $employee, '2026-09-02T21:00:00+06:00');

        $result = $this->calculate($employee, '2026-09-02');

        $this->assertFalse($result['incomplete']);
        $this->assertSame([0, 0], [$result['late_seconds'], $result['early_seconds']]);
    }

    public function test_margins_are_validated_so_a_window_cannot_reach_the_next_day(): void
    {
        $this->company('Synthetic Window Validation');
        $shiftId = $this->postJson('/api/attendance/setup/shifts', ['name' => 'Long'])->assertCreated()->json('shifts.0.id');
        $versions = '/api/attendance/setup/shifts/'.$shiftId.'/versions';

        $this->postJson($versions, $this->version('08:00', '20:00', false, 360, 360))->assertUnprocessable()->assertJsonValidationErrors(['punch_before_start_minutes']);
        $this->postJson($versions, $this->version('08:00', '20:00', false, 721, null))->assertUnprocessable()->assertJsonValidationErrors(['punch_before_start_minutes']);
        $this->postJson($versions, $this->version('08:00', '20:00', false, -1, null))->assertUnprocessable();
        $this->postJson($versions, $this->version('08:00', '20:00', false, 300, 300))->assertCreated()
            ->assertJsonPath('shifts.0.versions.0.punch_before_start_minutes', 300)
            ->assertJsonPath('shifts.0.versions.0.punch_after_end_minutes', 300);
    }

    /**
     * GAP-P1-PW-01: verified legacy windows (07:30/07:00/06:00 to 05:50-05:55 next
     * morning) are stored without truncation; a single margin of 1440 and a total
     * window of 24 hours stay refused by both the API and the database.
     */
    public function test_legacy_margins_up_to_1439_minutes_are_accepted_and_the_24_hour_total_still_refused(): void
    {
        $this->company('Synthetic Window Legacy');
        $shiftId = $this->postJson('/api/attendance/setup/shifts', ['name' => 'Legacy'])->assertCreated()->json('shifts.0.id');
        $versions = '/api/attendance/setup/shifts/'.$shiftId.'/versions';

        $this->postJson($versions, $this->version('08:00', '17:00', false, 120, 1440))->assertUnprocessable()->assertJsonValidationErrors(['punch_after_end_minutes']);
        $this->postJson($versions, $this->version('08:00', '17:00', false, 120, 780))->assertUnprocessable()->assertJsonValidationErrors(['punch_before_start_minutes']);
        $this->postJson($versions, $this->version('08:00', '17:00', false, 120, 770))->assertCreated()
            ->assertJsonPath('shifts.0.versions.0.punch_after_end_minutes', 770);
        foreach ([['09:00', '17:30', 90, 745], ['08:00', '17:00', 60, 775]] as $i => [$start, $end, $before, $after]) {
            $other = collect($this->postJson('/api/attendance/setup/shifts', ['name' => 'Legacy '.$i])->assertCreated()->json('shifts'))->firstWhere('name', 'Legacy '.$i)['id'];
            $this->postJson('/api/attendance/setup/shifts/'.$other.'/versions', $this->version($start, $end, false, $before, $after))->assertCreated();
        }

        $row = ShiftVersion::query()->where('shift_id', $shiftId)->firstOrFail();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::transaction(fn () => DB::table('shift_versions')->where('id', $row->id)->update(['punch_before_start_minutes' => 0, 'punch_after_end_minutes' => 1440]));
    }

    /**
     * GAP-P1-PW-01 with the approved shift-start attribution: a 05:40 punch on the
     * next morning counts for the previous date (window 06:00 -> 05:50 +1), and
     * the next date, whose window opens at 06:00, does not see it.
     */
    public function test_a_next_morning_punch_inside_a_long_window_counts_for_the_shift_start_date(): void
    {
        $company = $this->company('Synthetic Window Next Morning');
        $employee = $this->employee($company, 'NX-1');
        $general = $this->shiftViaApi('General 8-17 legacy', '08:00', '17:00', false, 120, 770);
        $this->assign($company, $employee, $general);
        $in = $this->punch($company, $employee, '2026-09-02T07:50:00+06:00');
        $out = $this->punch($company, $employee, '2026-09-03T05:40:00+06:00');
        $nextIn = $this->punch($company, $employee, '2026-09-03T07:55:00+06:00');
        $nextOut = $this->punch($company, $employee, '2026-09-03T17:10:00+06:00');

        $first = $this->calculate($employee, '2026-09-02');
        $second = $this->calculate($employee, '2026-09-03');

        $this->assertSame([$in->id, $out->id, false], [$first['selected_in_event_id'], $first['selected_out_event_id'], $first['incomplete']]);
        $this->assertSame([$nextIn->id, $nextOut->id], [$second['selected_in_event_id'], $second['selected_out_event_id']]);
    }

    /**
     * GAP-P1-PW-01: a long after-window that meets an earlier-opening rostered shift
     * on the next date is still refused for both dates, never guessed.
     */
    public function test_a_long_after_window_shared_with_the_next_dates_early_shift_is_refused_for_both_dates(): void
    {
        $company = $this->hybridCompany('Synthetic Window Long Shared');
        $employee = $this->employee($company, 'LS-1');
        $general = $this->shiftViaApi('General 8-17 long', '08:00', '17:00', false, 120, 770);
        $early = $this->shiftViaApi('Early 05-13', '05:00', '13:00', false, 60, 60);
        $this->assign($company, $employee, $general);
        $this->rosterShift($company, $employee, $early, '2026-09-03');
        $this->punch($company, $employee, '2026-09-02T07:58:00+06:00');
        $this->punch($company, $employee, '2026-09-03T04:30:00+06:00');
        $this->punch($company, $employee, '2026-09-03T13:05:00+06:00');

        $this->assertStringContainsString('2026-09-03 04:30:00', $this->refused($employee, '2026-09-02'));
        $this->assertStringContainsString('2026-09-03 04:30:00', $this->refused($employee, '2026-09-03'));
    }

    public function test_a_punch_inside_two_adjacent_windows_is_refused_instead_of_guessed(): void
    {
        $company = $this->company('Synthetic Window Ambiguous');
        AttendancePolicy::query()->where('company_id', $company->id)->update(['shift_winner' => 'hybrid']);
        $employee = $this->employee($company, 'WA-1');
        $night = $this->shiftViaApi('Night long', '22:00', '06:00', true, 0, 180);
        $day = $this->shiftViaApi('Day early', '09:00', '18:00', false, 120, 0);
        $this->assign($company, $employee, $day);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $night, 'candidate_kind' => 'roster', 'roster_work_date' => '2026-09-02', 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => auth()->id(), 'published_at' => now()]);
        $this->punch($company, $employee, '2026-09-02T22:00:00+06:00');
        $this->punch($company, $employee, '2026-09-03T08:00:00+06:00');

        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['punch_window']);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-03'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['punch_window']);
    }

    /**
     * ATT-WINDOW-02A A + F: without margins, Night (19:00-03:00) on 2 Sep and
     * General (whole calendar day) on 3 Sep share 3 Sep 00:00-03:00. A punch
     * inside that span, or exactly on 03:00:00, refuses both dates; nothing is
     * written and the earlier stored result is unchanged.
     */
    public function test_a_no_margin_night_and_general_day_refuse_a_shared_punch_inside_or_on_the_boundary(): void
    {
        $company = $this->hybridCompany('Synthetic Window No Margin');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $inside = $this->employee($company, 'NM-1');
        $onBoundary = $this->employee($company, 'NM-2');
        foreach ([$inside, $onBoundary] as $employee) {
            $this->assign($company, $employee, $general);
            $this->rosterShift($company, $employee, $night, '2026-09-02');
        }
        $this->punch($company, $inside, '2026-09-01T08:00:00+06:00');
        $this->punch($company, $inside, '2026-09-01T17:00:00+06:00');
        $stored = $this->calculate($inside, '2026-09-01');
        $this->punch($company, $inside, '2026-09-02T19:05:00+06:00');
        $this->punch($company, $inside, '2026-09-03T02:30:00+06:00');
        $this->punch($company, $inside, '2026-09-03T08:02:00+06:00');
        $this->punch($company, $inside, '2026-09-03T17:05:00+06:00');
        $this->punch($company, $onBoundary, '2026-09-02T19:05:00+06:00');
        $this->punch($company, $onBoundary, '2026-09-03T03:00:00+06:00');
        $before = $this->footprint($company);

        $message = $this->refused($inside, '2026-09-02');
        $this->assertStringContainsString('2026-09-03 02:30:00', $message);
        $this->assertStringContainsString('2026-09-02 and 2026-09-03', $message);
        $this->assertStringContainsString('2026-09-03 02:30:00', $this->refused($inside, '2026-09-03'));
        $this->assertStringContainsString('2026-09-03 03:00:00', $this->refused($onBoundary, '2026-09-02'));
        $this->assertStringContainsString('2026-09-03 03:00:00', $this->refused($onBoundary, '2026-09-03'));

        $this->assertSame($before, $this->footprint($company));
        $this->assertSame($stored['id'], $this->currentVersionId($inside, '2026-09-01'));
    }

    /**
     * ATT-WINDOW-02A B: the same overlapping windows calculate normally when no
     * stored punch lies in the shared span. A sub-second punch is stored as a
     * whole second and counts only on its own date.
     */
    public function test_overlapping_windows_without_a_shared_punch_calculate_normally(): void
    {
        $company = $this->hybridCompany('Synthetic Window Harmless Overlap');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $employee = $this->employee($company, 'HO-1');
        $this->assign($company, $employee, $general);
        $this->rosterShift($company, $employee, $night, '2026-09-02');
        $nightIn = $this->punch($company, $employee, '2026-09-02T19:05:00+06:00');
        $nightOut = $this->punch($company, $employee, '2026-09-02T23:50:00+06:00');
        $dayIn = $this->punch($company, $employee, '2026-09-03T08:05:00+06:00');
        $lateOut = $this->punch($company, $employee, '2026-09-03T23:59:59.600+06:00');

        $this->assertSame('23:59:59.000000', $lateOut->fresh()->event_at->copy()->timezone('Asia/Dhaka')->format('H:i:s.u'));
        $nightResult = $this->calculate($employee, '2026-09-02');
        $dayResult = $this->calculate($employee, '2026-09-03');

        $this->assertSame([$nightIn->id, $nightOut->id], [$nightResult['selected_in_event_id'], $nightResult['selected_out_event_id']]);
        $this->assertSame([$dayIn->id, $lateOut->id], [$dayResult['selected_in_event_id'], $dayResult['selected_out_event_id']]);
    }

    /**
     * ATT-WINDOW-02A C: Night followed by a weekly off whose reference shift is
     * also Night keeps the night out punch, even exactly at 03:00:00. With a
     * General reference shift the weekly off covers the whole calendar day, so
     * the same punch is ambiguous (the approved Q1 condition until ATT-WINDOW-02B).
     */
    public function test_night_followed_by_a_night_reference_weekly_off_stays_valid(): void
    {
        $company = $this->hybridCompany('Synthetic Window Weekly Off');
        AttendanceWeeklyOffRule::query()->create(['company_id' => $company->id, 'weekday' => Carbon::parse('2026-09-03')->dayOfWeek, 'effective_from' => '2026-01-01']);
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $nightReference = $this->employee($company, 'WO-1');
        $generalReference = $this->employee($company, 'WO-2');
        $this->assign($company, $nightReference, $night);
        $this->assign($company, $generalReference, $general);
        $this->rosterShift($company, $generalReference, $night, '2026-09-02');
        foreach ([$nightReference, $generalReference] as $employee) {
            $this->punch($company, $employee, '2026-09-02T19:05:00+06:00');
        }
        $out = $this->punch($company, $nightReference, '2026-09-03T03:00:00+06:00');
        $this->punch($company, $generalReference, '2026-09-03T02:55:00+06:00');

        $result = $this->calculate($nightReference, '2026-09-02');

        $this->assertFalse($result['incomplete']);
        $this->assertSame($out->id, $result['selected_out_event_id']);
        $this->assertStringContainsString('2026-09-03 02:55:00', $this->refused($generalReference, '2026-09-02'));
    }

    /**
     * ATT-WINDOW-02A D: with large margins, the windows of dates two days apart
     * can share a punch even when the date in between does not; both are refused.
     */
    public function test_large_margin_windows_two_days_apart_detect_a_shared_punch(): void
    {
        $company = $this->hybridCompany('Synthetic Window Two Days');
        $lateNight = $this->shiftViaApi('Late night long out', '23:00', '07:00', true, 0, 600);
        $early = $this->shiftViaApi('Early long in', '00:30', '08:30', false, 720, 0);
        $employee = $this->employee($company, 'TD-1');
        $this->assign($company, $employee, $early);
        $this->rosterShift($company, $employee, $lateNight, '2026-09-02');
        // 2 Sep window: 2 Sep 23:00 to 3 Sep 17:00. 3 Sep window: 2 Sep 12:30 to 3 Sep 08:30. 4 Sep window: 3 Sep 12:30 to 4 Sep 08:30.
        $this->punch($company, $employee, '2026-09-03T15:00:00+06:00');

        $this->assertStringContainsString('2026-09-02 and 2026-09-04', $this->refused($employee, '2026-09-02'));
        $this->assertStringContainsString('2026-09-04 and 2026-09-02', $this->refused($employee, '2026-09-04'));
    }

    /**
     * ATT-WINDOW-02A E: overlapping imported legacy windows refuse a shared punch
     * and allow punches outside the shared span. Imported rows stay unchanged.
     */
    public function test_overlapping_legacy_windows_refuse_a_shared_punch_and_allow_others(): void
    {
        $company = $this->company('Synthetic Window Legacy Overlap');
        AttendancePolicy::query()->where('company_id', $company->id)->update([
            'shift_winner' => 'roster',
            'punch_selection' => 'margin_first_and_last',
            'working_day_code' => 'W',
            'non_working_day_code' => 'H',
            'non_working_status_code' => 'H',
            'non_working_attended_status_code' => 'HP',
        ]);
        $shift = $this->shiftViaApi('Legacy day', '09:00', '17:30', false, null, null);
        $shared = $this->employee($company, 'LG-1');
        $separate = $this->employee($company, 'LG-2');
        foreach ([$shared, $separate] as $employee) {
            // 2 Sep window runs to 3 Sep 09:30 and overlaps 3 Sep's window, which starts at 07:30.
            $this->legacyDay($company, $employee, $shift, '2026-09-02', '2026-09-03T09:30:00+06:00');
            $this->legacyDay($company, $employee, $shift, '2026-09-03', '2026-09-04T05:55:00+06:00');
            $this->punch($company, $employee, '2026-09-02T08:00:00+06:00');
            $this->punch($company, $employee, '2026-09-02T17:40:00+06:00');
            $this->punch($company, $employee, '2026-09-03T17:40:00+06:00');
        }
        $this->punch($company, $shared, '2026-09-03T08:30:00+06:00');
        $this->punch($company, $separate, '2026-09-03T09:45:00+06:00');
        $legacyRows = $this->legacyRows($company);

        $this->assertStringContainsString('2026-09-02 and 2026-09-03', $this->refused($shared, '2026-09-02'));
        $this->assertStringContainsString('2026-09-03 and 2026-09-02', $this->refused($shared, '2026-09-03'));
        $this->calculate($separate, '2026-09-02');
        $this->calculate($separate, '2026-09-03');

        $this->assertSame($legacyRows, $this->legacyRows($company));
    }

    /**
     * ATT-WINDOW-02A G + H: a schedule change that makes a calculated day
     * ambiguous is reported by the recalculation preview and the freshness check
     * without touching the stored result. A finalized period keeps its own refusal.
     */
    public function test_previews_report_new_ambiguity_without_changing_stored_results_and_finalized_periods_still_win(): void
    {
        $company = $this->hybridCompany('Synthetic Window Reported');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $employee = $this->employee($company, 'RP-1');
        $this->assign($company, $employee, $general);
        $this->punch($company, $employee, '2026-09-03T02:30:00+06:00');
        $stored = $this->calculate($employee, '2026-09-03');
        $this->rosterShift($company, $employee, $night, '2026-09-02');
        $before = $this->footprint($company);

        $recalculation = app(AttendanceRecalculation::class)->preview($company->id, '2026-09-03', '2026-09-03', [$employee->id]);
        $freshness = app(AttendanceFreshnessCheck::class)->check($company->id, '2026-09-01', '2026-09-05');

        $day = collect($recalculation['days'])->firstWhere('work_date', '2026-09-03');
        $this->assertSame('error', $day['outcome']);
        $this->assertStringContainsString('2026-09-03 02:30:00', implode(' ', $day['reasons']));
        $this->assertSame(['2026-09-03'], array_column($freshness['unevaluable'], 'work_date'));
        $this->assertStringContainsString('2026-09-03 02:30:00', implode(' ', $freshness['unevaluable'][0]['changes']));
        $this->assertSame($before, $this->footprint($company));
        $this->assertSame($stored['id'], $this->currentVersionId($employee, '2026-09-03'));

        AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-03'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['work_date'])
            ->assertJsonMissingValidationErrors(['punch_window']);
        $this->assertSame($stored['id'], $this->currentVersionId($employee, '2026-09-03'));
    }

    /**
     * ATT-WINDOW-02A I: a batch run creates the days it can, lists the ambiguous
     * days as failed, and leaves an earlier stored result untouched.
     */
    public function test_batch_processing_fails_only_the_ambiguous_days_and_keeps_existing_results(): void
    {
        $company = $this->hybridCompany('Synthetic Window Batch');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $employee = $this->employee($company, 'BT-1');
        $this->assign($company, $employee, $general);
        $this->rosterShift($company, $employee, $night, '2026-09-02');
        foreach (['2026-08-31', '2026-09-01'] as $date) {
            $this->punch($company, $employee, $date.'T08:00:00+06:00');
            $this->punch($company, $employee, $date.'T17:00:00+06:00');
        }
        $stored = $this->calculate($employee, '2026-09-01');
        $this->punch($company, $employee, '2026-09-02T19:05:00+06:00');
        $this->punch($company, $employee, '2026-09-03T02:30:00+06:00');
        $this->punch($company, $employee, '2026-09-03T08:05:00+06:00');

        $batch = app(AttendanceBatchCalculation::class);
        $preview = $batch->preview($company->id, '2026-08-31', '2026-09-03', [$employee->id]);
        $outcome = $batch->execute($company->id, '2026-08-31', '2026-09-03', [$employee->id], $preview['preview_token'], 'ATT-WINDOW-02A synthetic batch');

        $this->assertSame(['2026-08-31'], array_column($outcome['processed'], 'work_date'));
        $this->assertSame(['2026-09-02', '2026-09-03'], array_column($outcome['failed'], 'work_date'));
        $this->assertStringContainsString('2026-09-03 02:30:00', implode(' ', $outcome['failed'][0]['reasons']));
        $this->assertSame($stored['id'], $this->currentVersionId($employee, '2026-09-01'));
        $this->assertSame(1, DB::table('attendance_day_result_versions')->where('employee_id', $employee->id)->whereDate('work_date', '2026-09-01')->count());
        $this->assertFalse(AttendanceDayResult::query()->where('employee_id', $employee->id)->whereIn('work_date', ['2026-09-02', '2026-09-03'])->exists());
    }

    private function hybridCompany(string $name): Company
    {
        $company = $this->company($name);
        AttendancePolicy::query()->where('company_id', $company->id)->update(['shift_winner' => 'hybrid']);

        return $company;
    }

    private function rosterShift(Company $company, Employee $employee, string $shiftId, string $workDate): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'roster', 'roster_work_date' => $workDate, 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => auth()->id(), 'published_at' => now()]);
    }

    /**
     * An imported legacy roster day: in margin 07:30, shift 09:00-17:30, absent after 10:00.
     */
    private function legacyDay(Company $company, Employee $employee, string $shiftId, string $workDate, string $windowEndsAt): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'roster', 'roster_work_date' => $workDate, 'source_system' => 'synthetic_window_test']);
        RosterSourceDay::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $shiftId,
            'work_date' => $workDate,
            'source_day_code' => 'W',
            'always_present' => false,
            'source_roster_flag' => 'No',
            'window_starts_at' => Carbon::parse($workDate.'T07:30:00+06:00')->utc(),
            'window_ends_at' => Carbon::parse($windowEndsAt)->utc(),
            'shift_starts_at' => Carbon::parse($workDate.'T09:00:00+06:00')->utc(),
            'shift_ends_at' => Carbon::parse($workDate.'T17:30:00+06:00')->utc(),
            'absent_after_at' => Carbon::parse($workDate.'T10:00:00+06:00')->utc(),
            'source_system' => 'synthetic_window_test',
            'source_key' => $employee->employee_code.':'.$workDate,
            'source_catalog_key' => 'synthetic',
            'source_employee_key' => $employee->employee_code,
            'source_shift_key' => 'synthetic',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function legacyRows(Company $company): array
    {
        return DB::table('roster_source_days')->where('company_id', $company->id)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function refused(Employee $employee, string $workDate): string
    {
        return (string) $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['punch_window'])
            ->json('errors.punch_window.0');
    }

    /**
     * @return array<string, int>
     */
    private function footprint(Company $company): array
    {
        $counts = [];
        foreach (['punch_events', 'attendance_day_results', 'attendance_day_result_versions', 'audit_events', 'roster_source_days'] as $table) {
            $counts[$table] = DB::table($table)->where('company_id', $company->id)->count();
        }
        $counts['punch_fingerprint'] = crc32((string) json_encode(DB::table('punch_events')->where('company_id', $company->id)->orderBy('id')->get(['id', 'event_at'])));

        return $counts;
    }

    private function currentVersionId(Employee $employee, string $workDate): ?string
    {
        return AttendanceDayResult::query()->where('employee_id', $employee->id)->whereDate('work_date', $workDate)->value('current_version_id');
    }

    private function company(string $name): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);

        return $company;
    }

    private function shiftViaApi(string $name, string $start, string $end, bool $crosses, ?int $before, ?int $after): string
    {
        $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => $name])->assertCreated()->json('shifts'))->firstWhere('name', $name)['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', $this->version($start, $end, $crosses, $before, $after))->assertCreated();

        return $shiftId;
    }

    /**
     * @return array<string, mixed>
     */
    private function version(string $start, string $end, bool $crosses, ?int $before, ?int $after): array
    {
        return ['start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01', 'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after];
    }

    private function assign(Company $company, Employee $employee, string $shiftId): void
    {
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $shiftId, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->assertSame(1, ShiftVersion::query()->where('shift_id', $shiftId)->count());
        $this->assertTrue(Shift::query()->where('company_id', $company->id)->where('id', $shiftId)->exists());
    }

    private function punch(Company $company, Employee $employee, string $eventAt): PunchEvent
    {
        return app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic window test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('versions'))->last();
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }
}
