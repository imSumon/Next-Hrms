<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Attendance\AttendanceLocks;
use App\Attendance\AttendancePeriodRegistry;
use App\Attendance\AttendancePeriodReport;
use App\Attendance\LeaveImpactRegistry;
use App\Leave\LeavePositionRegistry;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceLeaveImpact;
use App\Models\AttendanceLeaveStatusCode;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePayrollHandoff;
use App\Models\AttendancePayrollHandoffLine;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\LeaveCancellationReviewer;
use App\Models\LeavePosition;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\LeaveType;
use App\Models\PunchRecordingWriter;
use App\Models\RosterSourceDay;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-LEAVE-01 on synthetic data. 2026-09-07 (Monday) to 2026-09-10 are
 * working days on a 09:00-18:00 shift split at 13:00; leave maps to LV and HLV.
 */
class AttendanceLeaveIntegrationTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    public function test_full_day_leave_wins_over_punches_and_days_without_punches(): void
    {
        $f = $this->fixture('Synthetic Leave Full');
        $operator = $this->operator($f);
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $this->punch($f, '2026-09-07T09:20:00+06:00');
        $this->punch($f, '2026-09-07T17:00:00+06:00');

        $this->actAs($operator, $f['company']);
        $withPunches = $this->calculate($f, '2026-09-07');
        $withoutPunches = $this->calculate($f, '2026-09-08');

        $this->assertSame(['LV', false, null, null, 'full', $leaveId], [$withPunches->status_code, $withPunches->incomplete, $withPunches->late_seconds, $withPunches->early_seconds, $withPunches->leave_portion, $withPunches->leave_request_id]);
        $this->assertNotNull($withPunches->selected_in_event_id);
        $this->assertSame(['LV', false, null, 'full'], [$withoutPunches->status_code, $withoutPunches->incomplete, $withoutPunches->selected_in_event_id, $withoutPunches->leave_portion]);

        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-08');
        $this->assertSame([2, 0, 0, 4], [$report['totals']['leave'], $report['totals']['present'], $report['totals']['incomplete'], $report['totals']['leave_half_units']]);
        $this->assertTrue($report['reconciled']);
        $this->assertSame([['punches_on_full_day_leave', '2026-09-07']], collect($report['leave_review'])->map(fn (array $row): array => [$row['kind'], $row['work_date']])->all());
        $this->assertSame([], app(AttendancePeriodRegistry::class)->finalizationBlockers($report));
    }

    public function test_half_day_leave_measures_only_the_worked_half_against_its_boundary(): void
    {
        $f = $this->fixture('Synthetic Leave Half', '10', 1, ['policy' => ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $operator = $this->operator($f);
        $first = $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'first_half');
        $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'second_half');
        $this->approvedLeave($f, '2026-09-09', '2026-09-09', 'second_half');
        foreach (['2026-09-07T08:55:00+06:00', '2026-09-07T13:10:00+06:00', '2026-09-07T18:00:00+06:00', '2026-09-08T09:00:00+06:00', '2026-09-08T12:30:00+06:00', '2026-09-08T17:00:00+06:00', '2026-09-09T09:00:00+06:00'] as $at) {
            $this->punch($f, $at);
        }

        $this->actAs($operator, $f['company']);
        $afternoon = $this->calculate($f, '2026-09-07');
        $morning = $this->calculate($f, '2026-09-08');
        $missingOut = $this->calculate($f, '2026-09-09');

        $this->assertSame(['HLV', 'first_half', $first, false, 600, 0], [$afternoon->status_code, $afternoon->leave_portion, $afternoon->leave_request_id, $afternoon->incomplete, $afternoon->late_seconds, $afternoon->early_seconds]);
        $this->assertSame('2026-09-07 13:10', $this->eventAt($afternoon->selected_in_event_id));
        $this->assertSame(['HLV', 'second_half', false, 0, 1800], [$morning->status_code, $morning->leave_portion, $morning->incomplete, $morning->late_seconds, $morning->early_seconds]);
        $this->assertSame('2026-09-08 12:30', $this->eventAt($morning->selected_out_event_id));
        $this->assertSame(['HLV', true, null], [$missingOut->status_code, $missingOut->incomplete, $missingOut->selected_out_event_id]);

        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-09');
        $this->assertSame([3, 3, 1, 0], [$report['totals']['half_leave'], $report['totals']['leave_half_units'], $report['totals']['half_leave_incomplete'], $report['totals']['incomplete']]);
        $this->assertTrue($report['reconciled']);
    }

    public function test_the_split_of_an_overnight_shift_lands_on_the_next_calendar_day(): void
    {
        $f = $this->fixture('Synthetic Leave Night', '10', 1, ['start' => '22:00', 'end' => '06:00', 'crosses_midnight' => true, 'split' => 240, 'policy' => ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $operator = $this->operator($f);
        $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'second_half');
        foreach (['2026-09-07T22:05:00+06:00', '2026-09-08T01:50:00+06:00', '2026-09-08T05:59:00+06:00'] as $at) {
            $this->punch($f, $at);
        }

        $this->actAs($operator, $f['company']);
        $night = $this->calculate($f, '2026-09-07');

        $this->assertSame(['HLV', 'second_half', 300, 600, false], [$night->status_code, $night->leave_portion, $night->late_seconds, $night->early_seconds, $night->incomplete]);
        $this->assertSame('2026-09-08 01:50', $this->eventAt($night->selected_out_event_id));
    }

    public function test_a_missing_mapping_or_split_blocks_only_the_affected_day(): void
    {
        $unmapped = $this->fixture('Synthetic Leave Unmapped', '10', 1, ['mapping' => false]);
        $operator = $this->operator($unmapped);
        $this->approvedLeave($unmapped, '2026-09-07', '2026-09-07');
        $this->actAs($operator, $unmapped['company']);
        $this->assertCalculationRefused($unmapped, '2026-09-07', 'Leave type Synthetic Annual has no full-day attendance status code. Map it in Attendance Setup before calculating this day.');
        $this->assertSame('A', $this->calculate($unmapped, '2026-09-08')->status_code);
        $this->assertNull(AttendanceDayResultVersion::query()->where('employee_id', $unmapped['employee']->id)->whereDate('work_date', '2026-09-07')->first());

        $noHalfCode = $this->fixture('Synthetic Leave No Half Code', '10', 1, ['half_code' => null]);
        $operator = $this->operator($noHalfCode);
        $this->approvedLeave($noHalfCode, '2026-09-07', '2026-09-07', 'first_half');
        $this->actAs($operator, $noHalfCode['company']);
        $this->assertCalculationRefused($noHalfCode, '2026-09-07', 'Leave type Synthetic Annual has no half-day attendance status code. Map it in Attendance Setup before calculating this day.');

        $noSplit = $this->fixture('Synthetic Leave No Split', '10', 1, ['split' => null]);
        $operator = $this->operator($noSplit);
        $this->approvedLeave($noSplit, '2026-09-07', '2026-09-07', 'second_half');
        $this->approvedLeave($noSplit, '2026-09-08', '2026-09-08');
        $this->actAs($operator, $noSplit['company']);
        $this->assertCalculationRefused($noSplit, '2026-09-07', 'The shift in force on this day has no half-day split. Add a shift version with the split in Attendance Setup before calculating half-day leave.');
        $this->assertSame('LV', $this->calculate($noSplit, '2026-09-08')->status_code);
    }

    public function test_legacy_roster_windows_apply_full_day_leave_and_refuse_half_day_leave(): void
    {
        $f = $this->fixture('Synthetic Leave VTL', '10', 1, ['policy' => ['shift_winner' => 'roster', 'punch_selection' => 'margin_first_and_last', 'working_day_code' => 'W', 'non_working_day_code' => 'H', 'non_working_status_code' => 'H', 'non_working_attended_status_code' => 'HP']]);
        foreach (['2026-09-07', '2026-09-08'] as $date) {
            ShiftAssignmentCandidate::query()->create(['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'shift_id' => $f['shift']->id, 'candidate_kind' => 'roster', 'roster_work_date' => $date, 'source_system' => 'synthetic_attendance_test']);
            $this->rosterWindow($f, $date);
        }
        $operator = $this->operator($f);
        $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'first_half');
        $this->punch($f, '2026-09-07T09:00:00+06:00');

        $this->actAs($operator, $f['company']);
        $full = $this->calculate($f, '2026-09-07');
        $this->assertSame(['LV', 'full', false], [$full->status_code, $full->leave_portion, $full->incomplete]);
        $this->assertNotNull($full->roster_source_day_id);
        $this->assertCalculationRefused($f, '2026-09-08', 'Half-day leave is not supported in the legacy roster-window mode: the legacy system defines no worked-half rule. Record full-day leave or calculate this day by correction.');
    }

    public function test_approval_and_cancellation_flag_calculated_days_once_and_recalculation_resolves_them(): void
    {
        $f = $this->fixture('Synthetic Leave Impacts');
        $operator = $this->operator($f);
        $this->actAs($operator, $f['company']);
        $presentVersion = $this->calculate($f, '2026-09-07');
        $this->calculate($f, '2026-09-08');

        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $impacts = AttendanceLeaveImpact::query()->where('leave_request_id', $leaveId)->orderBy('work_date')->get();
        $this->assertSame([['2026-09-07', 'leave_approved', 'pending', $presentVersion->id], ['2026-09-08', 'leave_approved', 'pending', $impacts[1]->flagged_version_id]], $impacts->map(fn (AttendanceLeaveImpact $impact): array => [$impact->work_date->toDateString(), $impact->source, $impact->state, $impact->flagged_version_id])->all());
        $this->assertSame(0, app(LeaveImpactRegistry::class)->flag(LeaveRequest::query()->find($leaveId), 'leave_approved'));
        $this->assertSame(2, AttendanceLeaveImpact::query()->where('leave_request_id', $leaveId)->count());

        $this->actAs($operator, $f['company']);
        $this->assertSame(2, count($this->getJson('/api/attendance/leave-impacts')->assertOk()->json('impacts')));
        $preview = $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-07', 'to' => '2026-09-07'])->assertOk();
        $this->assertSame('change', $preview->json('days.0.outcome'));
        $this->assertContains('Leave', $preview->json('days.0.reasons'));
        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-07', 'to' => '2026-09-07', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic leave approved'])->assertOk()->assertJsonPath('counts.recalculated', 1);
        $resolved = AttendanceLeaveImpact::query()->where('leave_request_id', $leaveId)->whereDate('work_date', '2026-09-07')->sole();
        $this->assertSame(['resolved', 'recalculated'], [$resolved->state, $resolved->resolution_kind]);
        $this->assertSame($leaveId, AttendanceDayResultVersion::query()->find($resolved->resolved_version_id)->leave_request_id);

        $reviewer = $this->member($f['company']);
        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $reviewer->id, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $cancellation = $this->postJson('/api/leave-requests/'.$leaveId.'/cancellation', ['reason' => 'Back at work'])->assertCreated()->json('cancellations.0.id');
        $this->actAs($reviewer, $f['company']);
        $this->postJson('/api/leave-cancellations/'.$cancellation.'/decision', ['decision' => 'approved', 'note' => 'Synthetic'])->assertOk();

        $rows = AttendanceLeaveImpact::query()->where('leave_request_id', $leaveId)->orderBy('work_date')->orderBy('source')->get()
            ->map(fn (AttendanceLeaveImpact $impact): array => [$impact->work_date->toDateString(), $impact->source, $impact->state, $impact->resolution_kind])->all();
        $this->assertSame([
            ['2026-09-07', 'leave_approved', 'resolved', 'recalculated'],
            ['2026-09-07', 'leave_cancelled', 'pending', null],
            ['2026-09-08', 'leave_approved', 'superseded', 'superseded_by_cancellation'],
            ['2026-09-08', 'leave_cancelled', 'pending', null],
        ], $rows);

        $this->actAs($operator, $f['company']);
        foreach (['2026-09-07', '2026-09-08'] as $date) {
            $version = $this->calculate($f, $date);
            $this->assertSame(['A', null, null], [$version->status_code, $version->leave_request_id, $version->leave_portion]);
        }
        $this->assertSame(0, AttendanceLeaveImpact::query()->where('state', 'pending')->count());
        $this->assertRefused(fn () => DB::table('attendance_leave_impacts')->where('leave_request_id', $leaveId)->delete(), '23514');
    }

    public function test_batch_calculation_applies_approved_leave_without_creating_impacts(): void
    {
        $f = $this->fixture('Synthetic Leave Batch');
        $operator = $this->operator($f);
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-07');

        $this->actAs($operator, $f['company']);
        $preview = $this->postJson('/api/attendance/batches/preview', ['from' => '2026-09-07', 'to' => '2026-09-08'])->assertOk();
        $this->postJson('/api/attendance/batches', ['from' => '2026-09-07', 'to' => '2026-09-08', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic batch'])->assertOk();

        $version = $this->current($f, '2026-09-07');
        $this->assertSame(['LV', $leaveId], [$version->status_code, $version->leave_request_id]);
        $this->assertSame('A', $this->current($f, '2026-09-08')->status_code);
        $this->assertSame(0, AttendanceLeaveImpact::query()->count());
    }

    public function test_an_approved_correction_is_kept_or_superseded_only_by_an_authorized_reasoned_decision(): void
    {
        $f = $this->fixture('Synthetic Leave Conflict', '10', 1, ['policy' => ['correction_fields' => 'status_code']]);
        $operator = $this->operator($f, false);
        $this->actAs($operator, $f['company']);
        foreach (['2026-09-07', '2026-09-08'] as $date) {
            $this->calculate($f, $date);
            $this->approveCorrection($f, $date, 'OD');
        }
        $corrections = [$this->current($f, '2026-09-07')->id, $this->current($f, '2026-09-08')->id];
        $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $impacts = AttendanceLeaveImpact::query()->orderBy('work_date')->pluck('id')->all();

        $this->actAs($operator, $f['company']);
        $list = $this->getJson('/api/attendance/leave-impacts')->assertOk();
        $this->assertSame([true, true, false], [$list->json('impacts.0.blocked_by_correction'), $list->json('impacts.1.blocked_by_correction'), $list->json('can_resolve_conflicts')]);
        $preview = $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-07', 'to' => '2026-09-07'])->assertOk();
        $this->assertSame(['An approved correction is the current result and a leave change is pending. Use Keep Correction or Supersede Correction.'], $preview->json('days.0.reasons'));
        try {
            app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-07');
            $this->fail('A recalculation replaced an approved correction.');
        } catch (ValidationException $exception) {
            $this->assertSame('This day has an approved correction. Recalculation would replace it.', $exception->errors()['work_date'][0]);
        }
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[0].'/supersede-correction', ['reason' => 'Leave wins'])->assertForbidden();
        $this->assertRefused(fn () => DB::table('attendance_leave_impacts')->where('id', $impacts[0])->update(['state' => 'correction_kept', 'resolution_kind' => 'correction_kept', 'resolved_version_id' => $corrections[0], 'resolved_by_user_id' => $operator->id, 'resolution_reason' => 'No grant', 'resolved_at' => now()]), '42501');

        AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'action_key' => AttendancePayrollActionGrant::RESOLVE_LEAVE_CONFLICT, 'authorized_at' => now()]);
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[0].'/supersede-correction', ['reason' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[0].'/supersede-correction', ['reason' => 'Leave wins'])->assertOk()->assertJsonPath('impact.state', 'resolved')->assertJsonPath('impact.resolution_kind', 'correction_superseded');
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[1].'/keep-correction', ['reason' => 'Outdoor duty stands'])->assertOk()->assertJsonPath('impact.state', 'correction_kept');
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[1].'/supersede-correction', ['reason' => 'Again'])->assertUnprocessable()->assertJsonPath('errors.impact.0', 'This leave impact is already correction_kept.');

        $superseding = $this->current($f, '2026-09-07');
        $this->assertSame(['correction_superseded', 'LV', $corrections[0]], [$superseding->generation_kind, $superseding->status_code, $superseding->previous_version_id]);
        $this->assertSame('correction', AttendanceDayResultVersion::query()->find($corrections[0])->generation_kind);
        $this->assertSame([$corrections[1], 'OD'], [$this->current($f, '2026-09-08')->id, $this->current($f, '2026-09-08')->status_code]);
        $this->assertSame(['Leave wins', 'Outdoor duty stands'], AuditEvent::query()->whereIn('action_kind', [AuditEvent::ACTION_LEAVE_IMPACT_CORRECTION_SUPERSEDED, AuditEvent::ACTION_LEAVE_IMPACT_CORRECTION_KEPT])->orderBy('id')->pluck('reason')->all());
    }

    public function test_pending_impacts_block_finalization_and_the_handoff_reconciles_leave_units_into_payroll(): void
    {
        $f = $this->fixture('Synthetic Leave Handoff');
        $operator = $this->operator($f);
        $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'second_half');
        $this->punch($f, '2026-09-08T09:00:00+06:00');
        $this->punch($f, '2026-09-08T13:00:00+06:00');
        $this->actAs($operator, $f['company']);
        foreach (['2026-09-07', '2026-09-08', '2026-09-09'] as $date) {
            $this->calculate($f, $date);
        }
        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-07', 'period_end' => '2026-09-09'])->assertCreated()->json('period.id');
        $this->approvedLeave($f, '2026-09-09', '2026-09-09');

        $this->actAs($operator, $f['company']);
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()
            ->assertJsonPath('errors.period_state.0', '1 employee-days still need recalculation or a correction decision after a leave approval or cancellation.');
        $this->assertRefused(fn () => DB::table('attendance_periods')->where('id', $period)->update(['period_state' => 'finalized', 'finalized_by_user_id' => $operator->id, 'finalized_at' => now()]), '23514');
        $this->calculate($f, '2026-09-09');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $handoffId = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');

        $handoff = AttendancePayrollHandoff::query()->find($handoffId);
        $this->assertSame([3, 2, 1, 5, 0, 0], [$handoff->line_count, $handoff->leave_count, $handoff->half_leave_count, $handoff->leave_half_units_total, $handoff->present_count, $handoff->incomplete_count]);
        $this->assertSame([['2026-09-07', 'leave', 2], ['2026-09-08', 'half_leave', 1], ['2026-09-09', 'leave', 2]], AttendancePayrollHandoffLine::query()->where('attendance_payroll_handoff_id', $handoffId)->orderBy('work_date')->get()
            ->map(fn (AttendancePayrollHandoffLine $line): array => [$line->work_date->toDateString(), $line->day_class, (int) $line->leave_half_units])->all());

        $keys = ['attendance.day_count', 'attendance.leave_days', 'attendance.half_leave_days', 'attendance.leave_half_day_units', 'attendance.half_leave_incomplete_days'];
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-07', 'period_end' => '2026-09-09', 'label' => 'Synthetic leave slice'])->assertCreated()->json('id');
        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod.'/runs', ['input_keys' => $keys])->assertCreated()->json('id');
        $taken = $this->postJson('/api/payroll/runs/'.$run.'/attendance', ['attendance_payroll_handoff_id' => $handoffId])->assertCreated();
        $this->assertSame(['attendance.day_count' => 3, 'attendance.half_leave_days' => 1, 'attendance.half_leave_incomplete_days' => 0, 'attendance.leave_days' => 2, 'attendance.leave_half_day_units' => 5], collect($taken->json('attendance_inputs'))->pluck('copied_value', 'input_key')->sortKeys()->all());
        $this->assertRefused(fn () => DB::table('attendance_payroll_handoffs')->where('id', $handoffId)->update(['leave_half_units_total' => 4]), '23514');
    }

    public function test_setup_maps_leave_codes_and_splits_and_impacts_stay_inside_the_company(): void
    {
        $north = $this->fixture('Synthetic Leave Setup North', '10', 1, ['mapping' => false]);
        $operator = $this->operator($north);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $north['company']->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $this->actAs($operator, $north['company']);
        $this->putJson('/api/attendance/setup/leave-status-codes/'.$north['type']->id, ['full_day_status_code' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['full_day_status_code']);
        $snapshot = $this->putJson('/api/attendance/setup/leave-status-codes/'.$north['type']->id, ['full_day_status_code' => 'AL', 'half_day_status_code' => 'HAL'])->assertOk();
        $this->assertSame(['AL', 'HAL'], [$snapshot->json('leave_status_codes.0.full_day_status_code'), $snapshot->json('leave_status_codes.0.half_day_status_code')]);
        // Scoped to this synthetic company: other companies (for example the UAT fixture) keep their own events.
        $this->assertSame(1, AuditEvent::query()->where('company_id', $north['company']->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_LEAVE_STATUS_CODE_SAVED)->count());

        $shift = $north['shift']->id;
        $this->postJson('/api/attendance/setup/shifts/'.$shift.'/versions', ['start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2027-01-01', 'half_split_minutes' => 540])
            ->assertUnprocessable()->assertJsonPath('errors.half_split_minutes.0', 'The half-day split must fall strictly inside the shift, after its start and before its end.');
        $this->postJson('/api/attendance/setup/shifts/'.$shift.'/versions', ['start_time' => '22:00', 'end_time' => '06:00', 'crosses_midnight' => true, 'effective_from' => '2027-01-01', 'half_split_minutes' => 300])->assertCreated()
            ->assertJsonPath('shifts.0.versions.1.half_split_minutes', 300);
        $versionId = ShiftVersion::query()->where('shift_id', $shift)->whereDate('effective_from', '2027-01-01')->value('id');
        $this->assertRefused(fn () => DB::table('shift_versions')->where('id', $versionId)->update(['half_split_minutes' => 200]), '23514');

        $this->calculate($north, '2026-09-07');
        $this->approvedLeave($north, '2026-09-07', '2026-09-07');
        $impact = AttendanceLeaveImpact::query()->sole();
        $south = $this->fixture('Synthetic Leave Setup South');
        $southOperator = $this->operator($south);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $southOperator->id, 'company_id' => $south['company']->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $this->actAs($southOperator, $south['company']);
        $this->assertSame([], $this->getJson('/api/attendance/leave-impacts')->assertOk()->json('impacts'));
        $this->postJson('/api/attendance/leave-impacts/'.$impact->id.'/keep-correction', ['reason' => 'Other company'])->assertNotFound();
        $this->putJson('/api/attendance/setup/leave-status-codes/'.$north['type']->id, ['full_day_status_code' => 'X'])->assertNotFound();
        $this->assertSame('AL', AttendanceLeaveStatusCode::query()->where('leave_type_id', $north['type']->id)->value('full_day_status_code'));
        $this->assertRefused(fn () => DB::table('attendance_leave_impacts')->insert(['id' => strtoupper((string) Str::ulid()), 'company_id' => $south['company']->id, 'employee_id' => $north['employee']->id, 'work_date' => '2026-09-07', 'leave_request_id' => $impact->leave_request_id, 'source' => 'leave_approved', 'state' => 'pending', 'flagged_version_id' => $impact->flagged_version_id, 'created_at' => now(), 'updated_at' => now()]), '23503');
    }

    public function test_cancelled_leave_kept_by_a_correction_counts_no_leave_in_report_handoff_or_payroll(): void
    {
        $f = $this->fixture('Synthetic Leave Kept After Cancel', '10', 1, ['policy' => ['correction_fields' => 'status_code']]);
        $operator = $this->operator($f);
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $this->actAs($operator, $f['company']);
        foreach (['2026-09-07', '2026-09-08'] as $date) {
            $this->calculate($f, $date);
            $this->approveCorrection($f, $date, 'OD');
        }
        $kept = $this->current($f, '2026-09-07');
        $this->assertSame([2, 4], $this->leaveTotals($f));

        $this->cancelLeave($f, $leaveId);
        $impacts = AttendanceLeaveImpact::query()->where('source', 'leave_cancelled')->orderBy('work_date')->pluck('id')->all();
        $this->actAs($operator, $f['company']);
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[0].'/keep-correction', ['reason' => 'Outdoor duty stands'])->assertOk();
        $this->postJson('/api/attendance/leave-impacts/'.$impacts[1].'/supersede-correction', ['reason' => 'Recalculate without leave'])->assertOk();

        $this->assertSame([$kept->id, 'OD', $leaveId, 'full'], [$this->current($f, '2026-09-07')->id, $this->current($f, '2026-09-07')->status_code, $this->current($f, '2026-09-07')->leave_request_id, $this->current($f, '2026-09-07')->leave_portion]);
        $this->assertSame(['correction_superseded', 'A', null], [$this->current($f, '2026-09-08')->generation_kind, $this->current($f, '2026-09-08')->status_code, $this->current($f, '2026-09-08')->leave_request_id]);
        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-08');
        $this->assertSame([0, 0, 0, 1, 1], [$report['totals']['leave'], $report['totals']['half_leave'], $report['totals']['leave_half_units'], $report['totals']['other'], $report['totals']['incomplete']]);
        $this->assertTrue($report['reconciled']);
        $this->assertSame([['leave_reference_not_effective', '2026-09-07', $leaveId, 'correction']], collect($report['leave_review'])->map(fn (array $row): array => [$row['kind'], $row['work_date'], $row['leave_request_id'], $row['generation_kind'] ?? null])->all());

        $handoff = $this->handOff($f, '2026-09-07', '2026-09-08');
        $this->assertSame([0, 0, 0, 1, 1], [$handoff->leave_count, $handoff->half_leave_count, $handoff->leave_half_units_total, $handoff->other_status_count, $handoff->incomplete_count]);
        $this->assertSame([['other', 0, null], ['incomplete', 0, null]], $this->handoffLines($handoff));
        $this->assertSame(['attendance.day_count' => 2, 'attendance.half_leave_days' => 0, 'attendance.leave_days' => 0, 'attendance.leave_half_day_units' => 0, 'attendance.other_status_days' => 1], $this->payrollInputs($handoff, '2026-09-07', '2026-09-08', ['attendance.day_count', 'attendance.leave_days', 'attendance.half_leave_days', 'attendance.leave_half_day_units', 'attendance.other_status_days']));
    }

    public function test_still_approved_leave_keeps_its_quantity_when_a_correction_changes_the_status(): void
    {
        $f = $this->fixture('Synthetic Leave Kept Approved', '10', 1, ['policy' => ['correction_fields' => 'status_code']]);
        $operator = $this->operator($f);
        $full = $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $half = $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'second_half');
        $this->actAs($operator, $f['company']);
        foreach (['2026-09-07', '2026-09-08', '2026-09-09'] as $date) {
            $this->calculate($f, $date);
            $this->approveCorrection($f, $date, 'OD');
        }
        $correctionBeforeLeave = $this->current($f, '2026-09-09');
        $late = $this->approvedLeave($f, '2026-09-09', '2026-09-09');
        $this->actAs($operator, $f['company']);
        $impact = AttendanceLeaveImpact::query()->where('leave_request_id', $late)->sole();
        $this->postJson('/api/attendance/leave-impacts/'.$impact->id.'/keep-correction', ['reason' => 'Correction stands'])->assertOk();

        $this->assertSame([$correctionBeforeLeave->id, null], [$this->current($f, '2026-09-09')->id, $this->current($f, '2026-09-09')->leave_request_id]);
        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-09');
        $this->assertSame([2, 1, 5, 0], [$report['totals']['leave'], $report['totals']['half_leave'], $report['totals']['leave_half_units'], $report['totals']['other']]);
        $this->assertSame([], collect($report['leave_review'])->where('kind', 'leave_reference_not_effective')->values()->all());

        $handoff = $this->handOff($f, '2026-09-07', '2026-09-09');
        $this->assertSame([2, 1, 5], [$handoff->leave_count, $handoff->half_leave_count, $handoff->leave_half_units_total]);
        $this->assertSame([['leave', 2, $full], ['half_leave', 1, $half], ['leave', 2, $late]], $this->handoffLines($handoff));
        $this->assertSame(['attendance.half_leave_days' => 1, 'attendance.leave_days' => 2, 'attendance.leave_half_day_units' => 5], $this->payrollInputs($handoff, '2026-09-07', '2026-09-09', ['attendance.leave_days', 'attendance.half_leave_days', 'attendance.leave_half_day_units']));
    }

    public function test_shift_margins_apply_around_the_split_without_counting_leave_half_punches(): void
    {
        $policy = ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0];
        $day = $this->fixture('Synthetic Leave Day Margins', '10', 1, ['before' => 30, 'after' => 60, 'policy' => $policy]);
        $operator = $this->operator($day);
        $this->approvedLeave($day, '2026-09-07', '2026-09-07', 'second_half');
        $this->approvedLeave($day, '2026-09-08', '2026-09-08', 'first_half');
        foreach (['2026-09-07T09:00:00+06:00', '2026-09-07T13:40:00+06:00', '2026-09-07T14:30:00+06:00', '2026-09-08T08:40:00+06:00', '2026-09-08T12:45:00+06:00', '2026-09-08T18:00:00+06:00'] as $at) {
            $this->punch($day, $at);
        }
        $this->actAs($operator, $day['company']);
        $morning = $this->calculate($day, '2026-09-07');
        $afternoon = $this->calculate($day, '2026-09-08');
        $this->assertSame(['2026-09-07 09:00', '2026-09-07 13:40', 0, 0, false], [$this->eventAt($morning->selected_in_event_id), $this->eventAt($morning->selected_out_event_id), $morning->late_seconds, $morning->early_seconds, $morning->incomplete]);
        $this->assertSame(['2026-09-08 12:45', '2026-09-08 18:00', 0, 0, false], [$this->eventAt($afternoon->selected_in_event_id), $this->eventAt($afternoon->selected_out_event_id), $afternoon->late_seconds, $afternoon->early_seconds, $afternoon->incomplete]);

        $night = $this->fixture('Synthetic Leave Night Margins', '10', 1, ['start' => '22:00', 'end' => '06:00', 'crosses_midnight' => true, 'split' => 240, 'before' => 30, 'after' => 60, 'policy' => $policy]);
        $operator = $this->operator($night);
        $this->approvedLeave($night, '2026-09-07', '2026-09-07', 'second_half');
        $this->approvedLeave($night, '2026-09-09', '2026-09-09', 'first_half');
        foreach (['2026-09-07T21:45:00+06:00', '2026-09-08T02:50:00+06:00', '2026-09-08T05:00:00+06:00', '2026-09-09T22:10:00+06:00', '2026-09-10T01:40:00+06:00', '2026-09-10T06:30:00+06:00'] as $at) {
            $this->punch($night, $at);
        }
        $this->actAs($operator, $night['company']);
        $firstNight = $this->calculate($night, '2026-09-07');
        $secondNight = $this->calculate($night, '2026-09-09');
        $this->assertSame(['2026-09-07 21:45', '2026-09-08 02:50', 0, 0], [$this->eventAt($firstNight->selected_in_event_id), $this->eventAt($firstNight->selected_out_event_id), $firstNight->late_seconds, $firstNight->early_seconds]);
        $this->assertSame(['2026-09-10 01:40', '2026-09-10 06:30', 0, 0], [$this->eventAt($secondNight->selected_in_event_id), $this->eventAt($secondNight->selected_out_event_id), $secondNight->late_seconds, $secondNight->early_seconds]);
    }

    public function test_two_approved_half_day_requests_make_one_combined_leave_day(): void
    {
        $f = $this->fixture('Synthetic Leave Combined', '10', 1, ['policy' => ['combined_leave_status_code' => 'CL']]);
        $casual = $this->secondLeaveType($f, 'Synthetic Casual', 'CA', 'HCA');
        $operator = $this->operator($f);
        $morning = $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'first_half');
        $this->actAs($operator, $f['company']);
        $this->assertSame('HLV', $this->calculate($f, '2026-09-07')->status_code);
        $afternoon = $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'second_half', $casual->id);
        $this->assertSame(1, AttendanceLeaveImpact::query()->where('leave_request_id', $afternoon)->where('state', 'pending')->count());

        $this->actAs($operator, $f['company']);
        $combined = $this->calculate($f, '2026-09-07');
        $this->assertSame(['CL', 'combined', $morning, $afternoon, false, null, null], [$combined->status_code, $combined->leave_portion, $combined->leave_request_id, $combined->second_half_leave_request_id, $combined->incomplete, $combined->late_seconds, $combined->early_seconds]);
        $this->assertSame([$f['type']->id, $casual->id], [LeaveRequest::query()->find($morning)->leave_type_id, LeaveRequest::query()->find($afternoon)->leave_type_id]);
        $this->assertSame(0, AttendanceLeaveImpact::query()->where('state', 'pending')->count());
        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-07');
        $this->assertSame([1, 0, 2], [$report['totals']['leave'], $report['totals']['half_leave'], $report['totals']['leave_half_units']]);
        $this->assertTrue($report['reconciled']);

        $first = $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'first_half');
        $second = $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'second_half', $casual->id);
        $this->actAs($operator, $f['company']);
        $this->calculate($f, '2026-09-08');
        $handoff = $this->handOff($f, '2026-09-08', '2026-09-08');
        $this->assertSame([1, 0, 2], [$handoff->leave_count, $handoff->half_leave_count, $handoff->leave_half_units_total]);
        $line = AttendancePayrollHandoffLine::query()->where('attendance_payroll_handoff_id', $handoff->id)->sole();
        $this->assertSame(['leave', 2, $first, $second], [$line->day_class, (int) $line->leave_half_units, $line->leave_request_id, $line->second_half_leave_request_id]);
        $this->assertSame(['attendance.half_leave_days' => 0, 'attendance.leave_days' => 1, 'attendance.leave_half_day_units' => 2], $this->payrollInputs($handoff, '2026-09-08', '2026-09-08', ['attendance.leave_days', 'attendance.half_leave_days', 'attendance.leave_half_day_units']));

        $this->cancelLeave($f, $morning);
        $this->actAs($operator, $f['company']);
        $remaining = $this->calculate($f, '2026-09-07');
        $this->assertSame(['HCA', 'second_half', $afternoon, null], [$remaining->status_code, $remaining->leave_portion, $remaining->leave_request_id, $remaining->second_half_leave_request_id]);
        $this->assertSame([$combined->id, 'combined', $afternoon], [$remaining->previous_version_id, AttendanceDayResultVersion::query()->find($combined->id)->leave_portion, AttendanceDayResultVersion::query()->find($combined->id)->second_half_leave_request_id]);
        $this->assertSame(0, AttendanceLeaveImpact::query()->where('state', 'pending')->count());
        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-07');
        $this->assertSame([0, 1, 1], [$report['totals']['leave'], $report['totals']['half_leave'], $report['totals']['leave_half_units']]);

        $north = $this->fixture('Synthetic Leave Combined Other');
        $foreign = $this->approvedLeave($north, '2026-09-09', '2026-09-09', 'second_half');
        $row = (array) DB::table('attendance_day_result_versions')->where('id', $combined->id)->first();
        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->insert(array_merge($row, ['id' => strtoupper((string) Str::ulid()), 'previous_version_id' => $remaining->id, 'second_half_leave_request_id' => $foreign])), '23503');
        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->insert(array_merge($row, ['id' => strtoupper((string) Str::ulid()), 'previous_version_id' => $remaining->id, 'second_half_leave_request_id' => null])), '23514');
    }

    public function test_a_combined_day_without_the_company_combined_code_is_refused(): void
    {
        $f = $this->fixture('Synthetic Leave Combined Unmapped');
        $operator = $this->operator($f);
        $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'first_half');
        $this->approvedLeave($f, '2026-09-07', '2026-09-07', 'second_half');
        $this->actAs($operator, $f['company']);
        $this->assertCalculationRefused($f, '2026-09-07', 'Two approved half-day leave requests cover this day and the company has no combined leave status code. Set it in Attendance Setup before calculating this day.');

        AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $this->putJson('/api/attendance/setup/combined-leave-status-code', ['combined_leave_status_code' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['combined_leave_status_code']);
        $this->putJson('/api/attendance/setup/combined-leave-status-code', ['combined_leave_status_code' => 'CL'])->assertOk()->assertJsonPath('combined_leave_status_code', 'CL');
        $this->assertSame(1, AuditEvent::query()->where('action_kind', AuditEvent::ACTION_ATTENDANCE_COMBINED_LEAVE_STATUS_SAVED)->count());
        $this->assertSame('CL', $this->calculate($f, '2026-09-07')->status_code);
    }

    public function test_approved_leave_on_a_day_made_non_working_resolves_on_recalculation_with_a_reason(): void
    {
        $f = $this->fixture('Synthetic Leave Became Holiday', '10', 1, ['policy' => ['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW', 'holiday_status_code' => 'H', 'holiday_attended_status_code' => 'HW']]);
        $operator = $this->operator($f);
        $this->actAs($operator, $f['company']);
        $this->calculate($f, '2026-09-07');
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $movements = LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count();
        AttendanceCalendarDay::query()->create(['company_id' => $f['company']->id, 'calendar_date' => '2026-09-07', 'day_kind' => 'holiday', 'name' => 'Synthetic late holiday']);

        $this->actAs($operator, $f['company']);
        $holiday = $this->calculate($f, '2026-09-07');
        $this->assertSame(['H', 'holiday', null], [$holiday->status_code, $holiday->day_kind, $holiday->leave_request_id]);
        $impact = AttendanceLeaveImpact::query()->where('leave_request_id', $leaveId)->sole();
        $this->assertSame(['resolved', 'recalculated', $holiday->id, 'Recalculated under the current schedule: the day is holiday, so the approved leave is not applied. The leave snapshot and balance are unchanged.'], [$impact->state, $impact->resolution_kind, $impact->resolved_version_id, $impact->resolution_reason]);
        $this->assertSame([LeaveRequest::APPROVED, $movements, 2], [LeaveRequest::query()->find($leaveId)->state, LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count(), LeaveRequestDay::query()->where('leave_request_id', $leaveId)->where('chargeable', true)->where('active', true)->count()]);
        $report = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-07');
        $this->assertSame([1, 0], [$report['totals']['non_working'], $report['totals']['leave_half_units']]);
        $this->assertSame([['leave_on_non_working_day', $leaveId]], collect($report['leave_review'])->map(fn (array $row): array => [$row['kind'], $row['leave_request_id']])->all());

        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-07', 'period_end' => '2026-09-07'])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        try {
            $this->calculate($f, '2026-09-07');
            $this->fail('A finalized day was recalculated.');
        } catch (ValidationException $exception) {
            $this->assertSame('This attendance period is finalized. Reopen it before changing results.', $exception->errors()['work_date'][0]);
        }
    }

    public function test_the_dashboard_counts_approved_leave_apart_from_absence(): void
    {
        $f = $this->fixture('Synthetic Leave Dashboard', '10', 1, ['policy' => ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $operator = $this->operator($f);
        $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $this->approvedLeave($f, '2026-09-08', '2026-09-08', 'first_half');
        $this->punch($f, '2026-09-08T13:10:00+06:00');
        $this->actAs($operator, $f['company']);
        $this->calculate($f, '2026-09-07');
        $this->calculate($f, '2026-09-08');

        $keys = ['results_calculated', 'present', 'calculated_absent', 'incomplete', 'non_working', 'other_status', 'leave', 'half_day_leave', 'half_day_leave_incomplete', 'late'];
        $full = array_intersect_key($this->getJson('/api/attendance/dashboard?date=2026-09-07')->assertOk()->json('day'), array_flip($keys));
        $half = array_intersect_key($this->getJson('/api/attendance/dashboard?date=2026-09-08')->assertOk()->json('day'), array_flip($keys));

        $this->assertSame(['results_calculated' => 1, 'present' => 0, 'calculated_absent' => 0, 'incomplete' => 0, 'non_working' => 0, 'other_status' => 0, 'leave' => 1, 'half_day_leave' => 0, 'half_day_leave_incomplete' => 0, 'late' => 0], $full);
        $this->assertSame(['results_calculated' => 1, 'present' => 0, 'calculated_absent' => 0, 'incomplete' => 0, 'non_working' => 0, 'other_status' => 0, 'leave' => 0, 'half_day_leave' => 1, 'half_day_leave_incomplete' => 1, 'late' => 1], $half);
    }

    public function test_wide_margins_stop_halfway_into_the_leave_half_and_leave_side_missing_punch_times_are_not_used(): void
    {
        $policy = ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0];
        $day = $this->fixture('Synthetic Leave Wide Margins', '10', 1, ['before' => 300, 'after' => 300, 'policy' => $policy + ['missing_punch_requests' => true]]);
        $operator = $this->operator($day);
        $reviewer = $this->member($day['company']);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $reviewer->id, 'company_id' => $day['company']->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, 'authorized_at' => now()]);
        $this->approvedLeave($day, '2026-09-07', '2026-09-07', 'second_half');
        $this->approvedLeave($day, '2026-09-08', '2026-09-08', 'first_half');
        $this->approvedLeave($day, '2026-09-09', '2026-09-09', 'second_half');
        foreach (['2026-09-07T09:00:00+06:00', '2026-09-07T13:20:00+06:00', '2026-09-07T16:30:00+06:00', '2026-09-08T10:00:00+06:00', '2026-09-08T12:30:00+06:00', '2026-09-08T18:00:00+06:00', '2026-09-09T09:00:00+06:00', '2026-09-10T09:00:00+06:00'] as $at) {
            $this->punch($day, $at);
        }
        $this->actAs($operator, $day['company']);
        $this->assertSame('2026-09-07 13:20', $this->eventAt($this->calculate($day, '2026-09-07')->selected_out_event_id));
        $this->assertSame('2026-09-08 12:30', $this->eventAt($this->calculate($day, '2026-09-08')->selected_in_event_id));

        $this->assertTrue($this->calculate($day, '2026-09-09')->incomplete);
        $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $day['employee']->id, 'work_date' => '2026-09-09', 'punch_side' => 'out', 'requested_event_at' => '2026-09-09T16:30:00+06:00', 'reason' => 'Synthetic leave-side time'])
            ->assertUnprocessable()->assertJsonPath('errors.requested_event_at.0', 'The requested time is outside the punch window for this day.');
        $inside = $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $day['employee']->id, 'work_date' => '2026-09-09', 'punch_side' => 'out', 'requested_event_at' => '2026-09-09T13:10:00+06:00', 'reason' => 'Synthetic worked-half time'])->assertCreated()->json('id');
        $this->actAs($reviewer, $day['company']);
        $this->postJson('/api/attendance/missing-punch-requests/'.$inside.'/decision', ['decision' => 'approved'])->assertOk();
        $this->assertSame([$inside, false], [$this->current($day, '2026-09-09')->override_out_request_id, $this->current($day, '2026-09-09')->incomplete]);

        $this->actAs($operator, $day['company']);
        $this->calculate($day, '2026-09-10');
        $stored = $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $day['employee']->id, 'work_date' => '2026-09-10', 'punch_side' => 'out', 'requested_event_at' => '2026-09-10T16:30:00+06:00', 'reason' => 'Synthetic full-day time'])->assertCreated()->json('id');
        $this->actAs($reviewer, $day['company']);
        $this->postJson('/api/attendance/missing-punch-requests/'.$stored.'/decision', ['decision' => 'approved'])->assertOk();
        $this->approvedLeave($day, '2026-09-10', '2026-09-10', 'second_half');
        $this->actAs($operator, $day['company']);
        $afterLeave = $this->calculate($day, '2026-09-10');
        $this->assertSame([null, null, true], [$afterLeave->override_out_request_id, $afterLeave->override_out_at, $afterLeave->incomplete]);
        $this->assertSame('applied', DB::table('attendance_missing_punch_requests')->where('id', $stored)->value('request_state'));

        $night = $this->fixture('Synthetic Leave Wide Night', '10', 1, ['start' => '22:00', 'end' => '06:00', 'crosses_midnight' => true, 'split' => 240, 'before' => 300, 'after' => 300, 'policy' => $policy]);
        $operator = $this->operator($night);
        $this->approvedLeave($night, '2026-09-07', '2026-09-07', 'second_half');
        foreach (['2026-09-07T22:00:00+06:00', '2026-09-08T03:30:00+06:00', '2026-09-08T05:30:00+06:00'] as $at) {
            $this->punch($night, $at);
        }
        $this->actAs($operator, $night['company']);
        $this->assertSame('2026-09-08 03:30', $this->eventAt($this->calculate($night, '2026-09-07')->selected_out_event_id));
    }

    public function test_leave_decision_locking_final_approval_holds_the_period_lock_and_refuses_finalized_dates(): void
    {
        $f = $this->fixture('Synthetic Leave Approval Lock');
        $key = AttendanceLocks::periodKey($f['company']->id);
        $probe = $this->lockProbe();
        try {
            $this->assertTrue($this->probeLock($probe, 'pg_try_advisory_xact_lock', $key), 'Nothing may hold the period lock before the decision.');
            $this->actAs($f['employee_user'], $f['company']);
            $leaveId = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-08'])->assertCreated()->json('id');
            $this->assertTrue($this->probeLock($probe, 'pg_try_advisory_xact_lock', $key), 'Submission is out of scope and must not take the period lock.');

            $this->actAs($f['approver1'], $f['company']);
            $seen = $this->recordDecision($probe, $key, fn () => $this->decide($leaveId, 'approved')->assertOk()->assertJsonPath('state', 'approved'));
            $this->assertFalse($seen['probe']['exclusive'], 'While the approval transaction is still open, finalization must be blocked.');
            $this->assertTrue($seen['probe']['shared'], 'Other writers must not be blocked.');
            $this->assertProtocolOrder($seen, 'insert into "leave_position_movements"');

            // Spans an open and a finalized period: the single range check must refuse it.
            $this->actAs($f['employee_user'], $f['company']);
            $blockedId = $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-10'])->assertCreated()->json('id');
            $this->period($f, '2026-09-01', '2026-09-09', 'open');
            $this->period($f, '2026-09-10', '2026-09-30', 'finalized');
            $this->actAs($f['approver1'], $f['company']);
            $this->decide($blockedId, 'approved')
                ->assertStatus(422)
                ->assertJsonPath('errors.start_date.0', 'The requested dates are inside a finalized attendance period.');
            $this->assertSame(LeaveRequest::PENDING, LeaveRequest::query()->find($blockedId)->state);
            $this->assertSame(0, LeavePositionMovement::query()->where('leave_request_id', $blockedId)->count());
            $this->assertSame(0, AttendanceLeaveImpact::query()->where('leave_request_id', $blockedId)->count());
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    public function test_leave_decision_locking_approved_cancellation_holds_the_period_lock_and_refuses_finalized_dates(): void
    {
        $f = $this->fixture('Synthetic Leave Cancellation Lock');
        $operator = $this->operator($f);
        $key = AttendanceLocks::periodKey($f['company']->id);
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $this->actAs($operator, $f['company']);
        $this->calculate($f, '2026-09-07');
        $reviewer = $this->member($f['company']);
        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $reviewer->id, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $cancellation = $this->postJson('/api/leave-requests/'.$leaveId.'/cancellation', ['reason' => 'Back at work'])->assertCreated()->json('cancellations.0.id');

        $probe = $this->lockProbe();
        try {
            $this->actAs($reviewer, $f['company']);
            $seen = $this->recordDecision($probe, $key, fn () => $this->postJson('/api/leave-cancellations/'.$cancellation.'/decision', ['decision' => 'approved', 'note' => 'Synthetic'])->assertOk());
            // The earlier approval and calculation in this same test transaction already hold the
            // shared key, so this probe alone does not attribute the lock to the cancellation path.
            // Attribution comes from assertProtocolOrder: the cancellation itself issues the lock,
            // inside its transaction, before its period check and its writes.
            $this->assertFalse($seen['probe']['exclusive'], 'While the cancellation transaction is still open, finalization must be blocked.');
            $this->assertProtocolOrder($seen, 'insert into "leave_position_movements"', 'insert into "attendance_leave_impacts"');

            $secondId = $this->approvedLeave($f, '2026-09-09', '2026-09-10');
            $this->actAs($f['employee_user'], $f['company']);
            $blocked = $this->postJson('/api/leave-requests/'.$secondId.'/cancellation', ['reason' => 'Back at work'])->assertCreated()->json('cancellations.0.id');
            $this->period($f, '2026-09-10', '2026-09-30', 'finalized');
            $this->actAs($reviewer, $f['company']);
            $this->postJson('/api/leave-cancellations/'.$blocked.'/decision', ['decision' => 'approved', 'note' => 'Synthetic'])
                ->assertStatus(422)
                ->assertJsonPath('errors.request.0', 'The leave dates are inside a finalized attendance period and cannot be cancelled.');
            $this->assertSame(LeaveRequest::APPROVED, LeaveRequest::query()->find($secondId)->state);
            $this->assertSame(0, LeavePositionMovement::query()->where('leave_request_id', $secondId)->whereNotNull('reverses_movement_id')->count());
            $this->assertSame(0, AttendanceLeaveImpact::query()->where('leave_request_id', $secondId)->where('source', 'leave_cancelled')->count());
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    /**
     * A second, independent PostgreSQL session on the test database. It only runs
     * non-blocking pg_try_* probes, so it writes nothing and holds nothing afterwards.
     */
    private function lockProbe(): \Illuminate\Database\Connection
    {
        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('pgsql_lock_probe');
        $this->assertSame('proedge_new_hrms_test', $probe->selectOne('select current_database() as name')->name);
        $this->assertNotSame(DB::selectOne('select pg_backend_pid() as pid')->pid, $probe->selectOne('select pg_backend_pid() as pid')->pid);

        return $probe;
    }

    private function probeLock(\Illuminate\Database\Connection $probe, string $function, string $key): bool
    {
        return (bool) $probe->selectOne('select '.$function.'(hashtext(?)::bigint) as acquired', [$key])->acquired;
    }

    /**
     * Records the decision's SQL in order and, at the moment its finalized-period check runs
     * (inside the still-open decision transaction), probes the lock from the other session.
     *
     * @return array{key: string, queries: list<array{sql: string, bindings: array<int, mixed>, level: int}>, probe: array{exclusive: ?bool, shared: ?bool}}
     */
    private function recordDecision(\Illuminate\Database\Connection $probe, string $key, callable $decision): array
    {
        $seen = ['key' => $key, 'queries' => [], 'probe' => ['exclusive' => null, 'shared' => null]];
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$seen, &$armed, $probe, $key): void {
            if (! $armed || $query->connectionName === 'pgsql_lock_probe') {
                return;
            }
            $seen['queries'][] = ['sql' => $query->sql, 'bindings' => $query->bindings, 'level' => $query->connection->transactionLevel()];
            if ($seen['probe']['exclusive'] === null && $this->isFinalizedCheck($query->sql, $query->bindings)) {
                $seen['probe'] = [
                    'exclusive' => $this->probeLock($probe, 'pg_try_advisory_xact_lock', $key),
                    'shared' => $this->probeLock($probe, 'pg_try_advisory_xact_lock_shared', $key),
                ];
            }
        });
        try {
            $decision();
        } finally {
            $armed = false;
        }

        return $seen;
    }

    /**
     * The lock is issued by the decision itself, inside its transaction, before its
     * finalized-period check, and the check precedes every listed write.
     *
     * @param  array{key: string, queries: list<array{sql: string, bindings: array<int, mixed>, level: int}>, probe: array<string, ?bool>}  $seen
     */
    private function assertProtocolOrder(array $seen, string ...$writes): void
    {
        $queries = $seen['queries'];
        $lock = $this->firstIndex($queries, fn (array $q): bool => str_contains($q['sql'], 'pg_advisory_xact_lock_shared') && ($q['bindings'][0] ?? null) === $seen['key']);
        $check = $this->firstIndex($queries, fn (array $q): bool => $this->isFinalizedCheck($q['sql'], $q['bindings']));
        $this->assertNotNull($lock, 'The decision must issue the shared period lock.');
        $this->assertNotNull($check, 'The decision must run its finalized-period check.');
        $this->assertGreaterThan(1, $queries[$lock]['level'], 'The lock must be taken inside the decision transaction.');
        $this->assertLessThan($check, $lock, 'The lock must be taken before the finalized-period check.');
        foreach ($writes as $write) {
            $index = $this->firstIndex($queries, fn (array $q): bool => str_starts_with($q['sql'], $write));
            $this->assertNotNull($index, 'Expected write not seen: '.$write);
            $this->assertLessThan($index, $check, 'The check must precede '.$write.'.');
        }
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function isFinalizedCheck(string $sql, array $bindings): bool
    {
        return str_contains($sql, '"attendance_periods"') && in_array('finalized', $bindings, true);
    }

    /**
     * @param  list<array<string, mixed>>  $queries
     */
    private function firstIndex(array $queries, callable $match): ?int
    {
        foreach ($queries as $index => $query) {
            if ($match($query)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Inserted directly so open()/finalize() locks do not enter the scenario.
     *
     * @param  array<string, mixed>  $f
     */
    private function period(array $f, string $from, string $to, string $state): void
    {
        AttendancePeriod::query()->create(['company_id' => $f['company']->id, 'period_start' => $from, 'period_end' => $to, 'period_state' => $state]);
    }

    /**
     * A second leave type with its own status codes and a confirmed balance.
     *
     * @param  array<string, mixed>  $f
     */
    private function secondLeaveType(array $f, string $name, string $fullCode, string $halfCode): LeaveType
    {
        $type = LeaveType::query()->create(['company_id' => $f['company']->id, 'name' => $name, 'status' => 'Active']);
        AttendanceLeaveStatusCode::query()->create(['company_id' => $f['company']->id, 'leave_type_id' => $type->id, 'full_day_status_code' => $fullCode, 'half_day_status_code' => $halfCode]);
        $position = LeavePosition::query()->create(['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'leave_type_id' => $type->id, 'proposed_amount' => '10', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'source_evidence' => 'Synthetic evidence', 'stated_basis' => 'Synthetic basis', 'status' => 'proposed', 'recorded_by_user_id' => $f['writer']->id]);
        $this->actAs($f['confirmer'], $f['company']);
        app(LeavePositionRegistry::class)->confirm($position, 'Synthetic confirmation');

        return $type;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approveCorrection(array $f, string $date, string $status): void
    {
        $correction = $this->postJson('/api/attendance/corrections', ['employee_id' => $f['employee']->id, 'work_date' => $date, 'status_code' => $status, 'reason' => 'Synthetic correction'])->assertCreated()->json('id');
        $requester = auth()->user();
        $checker = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $checker->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);
        $this->actAs($checker, $f['company']);
        $this->postJson('/api/attendance/corrections/'.$correction.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actAs($requester, $f['company']);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function cancelLeave(array $f, string $leaveId): void
    {
        $reviewer = $this->member($f['company']);
        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $reviewer->id, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $cancellation = $this->postJson('/api/leave-requests/'.$leaveId.'/cancellation', ['reason' => 'Back at work'])->assertCreated()->json('cancellations.0.id');
        $this->actAs($reviewer, $f['company']);
        $this->postJson('/api/leave-cancellations/'.$cancellation.'/decision', ['decision' => 'approved', 'note' => 'Synthetic'])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array{0: int, 1: int}
     */
    private function leaveTotals(array $f): array
    {
        $totals = app(AttendancePeriodReport::class)->build($f['company']->id, '2026-09-07', '2026-09-08')['totals'];

        return [$totals['leave'], $totals['leave_half_units']];
    }

    /**
     * Opens, finalizes and hands off the period as the signed-in operator.
     *
     * @param  array<string, mixed>  $f
     */
    private function handOff(array $f, string $from, string $to): AttendancePayrollHandoff
    {
        $period = $this->postJson('/api/attendance/periods', ['period_start' => $from, 'period_end' => $to])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();

        return AttendancePayrollHandoff::query()->findOrFail($this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id'));
    }

    /**
     * @return list<array{0: string, 1: int, 2: ?string}>
     */
    private function handoffLines(AttendancePayrollHandoff $handoff): array
    {
        return AttendancePayrollHandoffLine::query()->where('attendance_payroll_handoff_id', $handoff->id)->orderBy('work_date')->get()
            ->map(fn (AttendancePayrollHandoffLine $line): array => [$line->day_class, (int) $line->leave_half_units, $line->leave_request_id])->all();
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    private function payrollInputs(AttendancePayrollHandoff $handoff, string $from, string $to, array $keys): array
    {
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => $from, 'period_end' => $to, 'label' => 'Synthetic leave slice'])->assertCreated()->json('id');
        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod.'/runs', ['input_keys' => $keys])->assertCreated()->json('id');

        return collect($this->postJson('/api/payroll/runs/'.$run.'/attendance', ['attendance_payroll_handoff_id' => $handoff->id])->assertCreated()->json('attendance_inputs'))
            ->pluck('copied_value', 'input_key')->sortKeys()->all();
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function operator(array $f, bool $conflictGrant = true): User
    {
        $operator = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);
        $actions = [AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD, AttendancePayrollActionGrant::CONSUME_HANDOFF];
        if ($conflictGrant) {
            $actions[] = AttendancePayrollActionGrant::RESOLVE_LEAVE_CONFLICT;
        }
        foreach ($actions as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'action_key' => $action, 'authorized_at' => now()]);
        }

        return $operator;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approvedLeave(array $f, string $from, string $to, string $portion = 'full', ?string $leaveTypeId = null): string
    {
        $this->actAs($f['employee_user'], $f['company']);
        $leaveId = $this->submit($f, ['start_date' => $from, 'end_date' => $to, 'day_portion' => $portion] + ($leaveTypeId === null ? [] : ['leave_type_id' => $leaveTypeId]))->assertCreated()->json('id');
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($leaveId, 'approved')->assertOk()->assertJsonPath('state', 'approved');

        return $leaveId;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function punch(array $f, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($f['company']->id, [
            'employee_id' => $f['employee']->id,
            'identity_value' => $f['employee']->employee_code,
            'source_name' => 'synthetic leave attendance test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function calculate(array $f, string $date): AttendanceDayResultVersion
    {
        return app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, $date);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function current(array $f, string $date): AttendanceDayResultVersion
    {
        $id = DB::table('attendance_day_results')->where('company_id', $f['company']->id)->where('employee_id', $f['employee']->id)->whereDate('work_date', $date)->value('current_version_id');

        return AttendanceDayResultVersion::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function assertCalculationRefused(array $f, string $date, string $message): void
    {
        try {
            $this->calculate($f, $date);
            $this->fail('The day was calculated.');
        } catch (ValidationException $exception) {
            $this->assertSame($message, $exception->errors()['leave'][0]);
        }
    }

    private function eventAt(?string $eventId): string
    {
        return Carbon::parse((string) DB::table('punch_events')->where('id', $eventId)->value('event_at'))->timezone('Asia/Dhaka')->format('Y-m-d H:i');
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function rosterWindow(array $f, string $date): void
    {
        RosterSourceDay::query()->create([
            'company_id' => $f['company']->id,
            'employee_id' => $f['employee']->id,
            'shift_id' => $f['shift']->id,
            'work_date' => $date,
            'source_day_code' => 'W',
            'always_present' => false,
            'source_roster_flag' => 'No',
            'window_starts_at' => Carbon::parse($date.'T07:30:00+06:00')->utc(),
            'window_ends_at' => Carbon::parse($date.'T23:00:00+06:00')->utc(),
            'shift_starts_at' => Carbon::parse($date.'T09:00:00+06:00')->utc(),
            'shift_ends_at' => Carbon::parse($date.'T18:00:00+06:00')->utc(),
            'absent_after_at' => Carbon::parse($date.'T10:00:00+06:00')->utc(),
            'source_system' => 'synthetic_attendance_test',
            'source_key' => $f['employee']->employee_code.':'.$date,
            'source_catalog_key' => 'synthetic',
            'source_employee_key' => $f['employee']->employee_code,
            'source_shift_key' => 'synthetic',
        ]);
    }
}
