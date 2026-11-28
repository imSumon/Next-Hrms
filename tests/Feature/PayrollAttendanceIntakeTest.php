<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePayrollHandoffLine;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunAttendanceInput;
use App\Models\PayrollRunDeclaredInput;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Payroll\PayrollAttendanceIntake;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

class PayrollAttendanceIntakeTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    private const KEYS = ['attendance.day_count', 'attendance.present_days', 'attendance.absent_or_incomplete_days', 'attendance.late_seconds'];

    public function test_a_run_takes_a_finalized_handoff_once_and_the_copied_counts_reconcile(): void
    {
        $setup = $this->handedOffPeriod('Harbor Payroll Intake');
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic September slice'])->assertCreated();
        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();
        $this->assertSame('uses_declared_attendance', $run->json('attendance_usage'));
        $this->assertSame(1, $run->json('run_sequence'));

        $taken = $this->postJson('/api/payroll/runs/'.$run->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])->assertCreated();
        $repeat = $this->postJson('/api/payroll/runs/'.$run->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])->assertOk();

        $this->assertFalse($repeat->json('created'));
        $values = collect($taken->json('attendance_inputs'))->groupBy('employee_id')->map(fn ($rows) => collect($rows)->pluck('copied_value', 'input_key')->all());
        $this->assertSame(['attendance.absent_or_incomplete_days' => 0, 'attendance.day_count' => 2, 'attendance.late_seconds' => 600, 'attendance.present_days' => 2], $values[$setup['present']->id]);
        $this->assertSame(['attendance.absent_or_incomplete_days' => 2, 'attendance.day_count' => 2, 'attendance.late_seconds' => 0, 'attendance.present_days' => 0], $values[$setup['absent']->id]);
        $this->assertSame(8, PayrollRunAttendanceInput::query()->where('payroll_run_id', $run->json('id'))->count());

        $this->expectException(QueryException::class);
        DB::table('payroll_run_attendance_inputs')->where('payroll_run_id', $run->json('id'))->update(['copied_value' => 99]);
    }

    public function test_mismatched_dates_and_runs_without_attendance_inputs_are_refused(): void
    {
        $setup = $this->handedOffPeriod('Harbor Payroll Refuse');
        $wrongPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'label' => 'Synthetic month'])->assertCreated();
        $run = $this->postJson('/api/payroll/periods/'.$wrongPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();
        $this->postJson('/api/payroll/runs/'.$run->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])
            ->assertStatus(422)
            ->assertJsonPath('errors.attendance_payroll_handoff_id.0', 'The attendance period and the payroll period do not cover the same dates.');
        $this->postJson('/api/payroll/periods/'.$wrongPeriod->json('id').'/runs', ['input_keys' => []])
            ->assertStatus(422)
            ->assertJsonPath('errors.payroll_period_id.0', 'This payroll period already has a run in progress.');
        $this->postJson('/api/payroll/periods/'.$wrongPeriod->json('id').'/runs', ['input_keys' => ['attendance.overtime_pay']])
            ->assertStatus(422)
            ->assertJsonPath('errors.input_keys.0', 'Unknown payroll input: attendance.overtime_pay.');

        $samePeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic slice'])->assertCreated();
        $noAttendance = $this->postJson('/api/payroll/periods/'.$samePeriod->json('id').'/runs', ['input_keys' => []])->assertCreated();
        $this->assertSame('declares_no_attendance', $noAttendance->json('attendance_usage'));
        $this->postJson('/api/payroll/runs/'.$noAttendance->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])
            ->assertStatus(422)
            ->assertJsonPath('errors.payroll_run_id.0', 'Only an in-progress run that declares attendance inputs can take a handoff.');
        $this->assertSame(0, PayrollRunAttendanceInput::query()->where('company_id', $setup['company']->id)->count());
    }

    public function test_reopening_attendance_supersedes_the_run_and_a_new_run_takes_the_new_handoff(): void
    {
        $setup = $this->handedOffPeriod('Harbor Payroll Reopen');
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic slice'])->assertCreated();
        $first = $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();
        $this->postJson('/api/payroll/runs/'.$first->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])->assertCreated();

        $this->postJson('/api/attendance/periods/'.$setup['period'].'/reopen', ['reason' => 'Synthetic payroll query'])->assertOk();
        $this->assertSame('superseded', PayrollRun::query()->find($first->json('id'))?->run_state);
        $this->postJson('/api/payroll/runs/'.$first->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])->assertOk();

        $this->postJson('/api/attendance/periods/'.$setup['period'].'/finalize')->assertOk();
        $newHandoff = $this->postJson('/api/attendance/periods/'.$setup['period'].'/payroll-handoff')->assertCreated();
        $this->postJson('/api/payroll/runs/'.$first->json('id').'/attendance', ['attendance_payroll_handoff_id' => $newHandoff->json('id')])
            ->assertStatus(422)
            ->assertJsonPath('errors.attendance_payroll_handoff_id.0', 'This run already took a different attendance handoff.');
        $second = $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();
        $this->assertSame(2, $second->json('run_sequence'));
        $this->assertSame($first->json('id'), $second->json('previous_run_id'));
        $this->postJson('/api/payroll/runs/'.$second->json('id').'/attendance', ['attendance_payroll_handoff_id' => $setup['handoff']])
            ->assertStatus(422)
            ->assertJsonPath('errors.attendance_payroll_handoff_id.0', 'Only an exported attendance handoff in this company can be taken.');
        $this->postJson('/api/payroll/runs/'.$second->json('id').'/attendance', ['attendance_payroll_handoff_id' => $newHandoff->json('id')])->assertCreated();
    }

    public function test_payroll_intake_needs_its_grant_and_cannot_take_another_companys_handoff(): void
    {
        $other = $this->handedOffPeriod('Harbor Payroll Other');
        $own = $this->handedOffPeriod('Harbor Payroll Own');
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic slice'])->assertCreated();
        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();

        $this->postJson('/api/payroll/runs/'.$run->json('id').'/attendance', ['attendance_payroll_handoff_id' => $other['handoff']])
            ->assertStatus(422)
            ->assertJsonPath('errors.attendance_payroll_handoff_id.0', 'Only an exported attendance handoff in this company can be taken.');

        AttendancePayrollActionGrant::query()->where('user_id', $own['user']->id)->where('action_key', AttendancePayrollActionGrant::CONSUME_HANDOFF)->delete();
        $this->getJson('/api/payroll/periods')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::CONSUME_HANDOFF);
        $this->postJson('/api/payroll/runs/'.$run->json('id').'/attendance', ['attendance_payroll_handoff_id' => $own['handoff']])->assertForbidden();
        $this->assertSame(0, PayrollRunAttendanceInput::query()->whereIn('company_id', [$own['company']->id, $other['company']->id])->count());
    }

    public function test_payroll_period_and_run_creation_each_record_one_event(): void
    {
        $setup = $this->handedOffPeriod('Harbor Payroll Audit');
        $created = fn (string $action) => AuditEvent::query()->where('company_id', $setup['company']->id)->where('action_kind', $action);

        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => ' Synthetic slice '])->assertCreated();
        $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic copy'])
            ->assertStatus(422)
            ->assertJsonPath('errors.period_start.0', 'A payroll period already starts on this date.');
        $this->postJson('/api/payroll/periods', ['period_start' => '2026-09-04', 'period_end' => '2026-09-05', 'label' => ' '])->assertStatus(422);

        $periodEvent = $created(AuditEvent::ACTION_PAYROLL_PERIOD_CREATED)->sole();
        $this->assertSame(AuditEvent::SUBJECT_PAYROLL_PERIOD, $periodEvent->subject_kind);
        $this->assertSame($payrollPeriod->json('id'), $periodEvent->subject_id);
        $this->assertSame($setup['user']->id, $periodEvent->acting_user_id);
        $this->assertNull($periodEvent->previous_value);
        $this->assertSame(['period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic slice'], $periodEvent->new_value);

        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])->assertCreated();
        $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => self::KEYS])
            ->assertStatus(422)
            ->assertJsonPath('errors.payroll_period_id.0', 'This payroll period already has a run in progress.');
        $this->postJson('/api/payroll/periods/'.$payrollPeriod->json('id').'/runs', ['input_keys' => ['attendance.overtime_pay']])->assertStatus(422);

        $runEvent = $created(AuditEvent::ACTION_PAYROLL_RUN_CREATED)->sole();
        $this->assertSame(AuditEvent::SUBJECT_PAYROLL_RUN, $runEvent->subject_kind);
        $this->assertSame($run->json('id'), $runEvent->subject_id);
        $this->assertSame($setup['user']->id, $runEvent->acting_user_id);
        $this->assertNull($runEvent->previous_value);
        $this->assertSame([
            'payroll_period_id' => $payrollPeriod->json('id'),
            'run_sequence' => 1,
            'run_state' => 'in_progress',
            'attendance_usage' => 'uses_declared_attendance',
            'input_keys' => self::KEYS,
            'previous_run_id' => null,
        ], $runEvent->new_value);
        $this->assertSame(1, PayrollRun::query()->where('company_id', $setup['company']->id)->count());
    }

    public function test_an_audit_failure_rolls_back_payroll_period_and_run_creation(): void
    {
        $setup = $this->handedOffPeriod('Harbor Payroll Audit Failure');
        $existing = PayrollPeriod::query()->create(['company_id' => $setup['company']->id, 'period_start' => '2026-09-02', 'period_end' => '2026-09-03', 'label' => 'Synthetic slice']);
        $this->mock(EmployeeAuditTrail::class, function ($mock): void {
            $mock->shouldReceive('record')->twice()->andThrow(new \RuntimeException('audit failed'));
        });

        $this->postJson('/api/payroll/periods', ['period_start' => '2026-10-01', 'period_end' => '2026-10-02', 'label' => 'Synthetic October'])->assertStatus(500);
        $this->postJson('/api/payroll/periods/'.$existing->id.'/runs', ['input_keys' => self::KEYS])->assertStatus(500);

        $this->assertSame([$existing->id], PayrollPeriod::query()->where('company_id', $setup['company']->id)->pluck('id')->all());
        $this->assertSame(0, PayrollRun::query()->where('company_id', $setup['company']->id)->count());
        $this->assertSame(0, PayrollRunDeclaredInput::query()->where('company_id', $setup['company']->id)->count());
        $this->assertSame(0, AuditEvent::query()->where('company_id', $setup['company']->id)->whereIn('action_kind', [AuditEvent::ACTION_PAYROLL_PERIOD_CREATED, AuditEvent::ACTION_PAYROLL_RUN_CREATED])->count());
    }

    public function test_worked_non_working_days_late_days_and_early_seconds_are_copied_as_declared_inputs(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Payroll Facts');
        AttendanceCalendarDay::query()->create(['company_id' => $f['company']->id, 'calendar_date' => '2026-09-08', 'day_kind' => 'holiday', 'name' => 'Synthetic unworked holiday']);
        $this->approveLeave($f, $operator, '2026-09-07', 'second_half');
        $saved = $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $f['employee']->id, 'work_date' => '2026-09-05', 'kind' => 'off']]])->assertCreated()->json('saved');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => collect($saved)->pluck('id')->all()])->assertOk();
        foreach ([
            '2026-09-01T09:04:00', '2026-09-01T17:55:00',
            '2026-09-02T09:00:00', '2026-09-02T18:00:00',
            '2026-09-03T09:20:00', '2026-09-03T17:30:00',
            '2026-09-04T10:00:00', '2026-09-04T14:00:00',
            '2026-09-05T10:00:00', '2026-09-05T15:00:00',
            '2026-09-06T09:30:00',
            '2026-09-07T09:15:00', '2026-09-07T13:00:00',
        ] as $at) {
            $this->punchAt($f, $at.'+06:00');
        }
        $dates = ['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05', '2026-09-06', '2026-09-07', '2026-09-08'];
        $this->calculateDays($f, $dates);
        $this->assertSame(
            [['working', 0, 0], ['holiday', null, null], ['working', 1200, 1800], ['weekly_off', null, null], ['roster_off', null, null], ['working', 1800, null], ['working', 900, 0], ['holiday', null, null]],
            array_map(fn (string $date): array => [$this->currentVersion($f, $date)->day_kind, $this->currentVersion($f, $date)->late_seconds, $this->currentVersion($f, $date)->early_seconds], $dates),
        );

        [, $handoff] = $this->handOffPeriod('2026-09-01', '2026-09-08');
        $keys = array_keys(PayrollAttendanceIntake::ATTENDANCE_INPUTS);
        [$run, $taken] = $this->takeInputs('2026-09-01', '2026-09-08', $keys, $handoff);

        $this->assertSame([
            'attendance.absent_or_incomplete_days' => 1,
            'attendance.day_count' => 8,
            'attendance.early_seconds' => 1800,
            'attendance.half_leave_days' => 1,
            'attendance.half_leave_incomplete_days' => 0,
            'attendance.holiday_worked_days' => 1,
            'attendance.late_days' => 3,
            'attendance.late_seconds' => 3900,
            'attendance.leave_days' => 0,
            'attendance.leave_half_day_units' => 1,
            'attendance.non_working_days' => 4,
            'attendance.other_status_days' => 0,
            'attendance.present_days' => 2,
            'attendance.weekly_off_worked_days' => 2,
        ], $taken);
        $repeat = $this->postJson('/api/payroll/runs/'.$run.'/attendance', ['attendance_payroll_handoff_id' => $handoff])->assertOk();
        $this->assertFalse($repeat->json('created'));
        $this->assertSame(count($keys), PayrollRunAttendanceInput::query()->where('payroll_run_id', $run)->count());
    }

    /**
     * ATT-CALC-LOGIC-13 (strict freshness, Option B): corrections keep their day kind; a
     * historical current version without a day kind is stale, blocks finalization with a
     * "Day type" explanation, and is brought up to date only by the authorized
     * recalculation workflow, which adds a version and leaves the old ones unchanged.
     */
    public function test_corrections_keep_the_day_kind_and_historical_versions_are_recalculated_before_closing(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Payroll Fact History');
        AttendanceCalendarDay::query()->create(['company_id' => $f['company']->id, 'calendar_date' => '2026-09-05', 'day_kind' => 'holiday', 'name' => 'Synthetic second holiday']);
        foreach (['2026-09-02T09:00:00', '2026-09-02T18:00:00', '2026-09-04T10:00:00', '2026-09-04T14:00:00', '2026-09-05T10:00:00', '2026-09-05T14:00:00'] as $at) {
            $this->punchAt($f, $at.'+06:00');
        }
        $this->calculateDays($f, ['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05']);
        $this->approveCorrection($f, $operator, '2026-09-02', 'OD');
        $this->approveCorrection($f, $operator, '2026-09-04', 'HW');
        $holidayCorrection = $this->currentVersion($f, '2026-09-02');
        $weeklyOffCorrection = $this->currentVersion($f, '2026-09-04');
        $this->assertSame(['correction', 'OD', 'holiday'], [$holidayCorrection->generation_kind, $holidayCorrection->status_code, $holidayCorrection->day_kind]);
        $this->assertSame(['correction', 'HW', 'weekly_off'], [$weeklyOffCorrection->generation_kind, $weeklyOffCorrection->status_code, $weeklyOffCorrection->day_kind]);
        $first = $this->withoutDayKind($f, '2026-09-05', true);
        $second = $this->withoutDayKind($f, '2026-09-05', true);
        $this->assertSame([null, null, $first->id], [$first->day_kind, $second->day_kind, $second->previous_version_id]);

        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-05'])->assertCreated()->json('period.id');
        $refused = implode(' ', $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()->json('errors.period_state'));
        $this->assertStringContainsString('1 employee-days are out of date', $refused);
        $this->assertStringContainsString('2026-09-05 (Day type)', $refused);

        $recalculated = $this->recalculateHistoricalDay('2026-09-05');
        $this->assertSame([$second->id, 'holiday', 'HW', 'calculated'], [$recalculated->previous_version_id, $recalculated->day_kind, $recalculated->status_code, $recalculated->generation_kind]);
        $this->assertSame([null, null], [$first->fresh()->day_kind, $second->fresh()->day_kind]);
        $this->assertRefused(fn () => DB::table('attendance_day_result_versions')->where('id', $second->id)->update(['day_kind' => 'holiday']), 'P0001');
        $this->assertSame([$holidayCorrection->id, $weeklyOffCorrection->id], [$this->currentVersion($f, '2026-09-02')->id, $this->currentVersion($f, '2026-09-04')->id], 'Approved corrections are never recalculated.');

        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $handoff = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');
        $this->assertSame(
            [['incomplete', 'A'], ['non_working', 'OD'], ['incomplete', 'A'], ['non_working', 'HW'], ['non_working', 'HW']],
            AttendancePayrollHandoffLine::query()->where('attendance_payroll_handoff_id', $handoff)->orderBy('work_date')->get()->map(fn (AttendancePayrollHandoffLine $line): array => [$line->day_class, $line->status_code])->all(),
        );
        [, $taken] = $this->takeInputs('2026-09-01', '2026-09-05', ['attendance.non_working_days', 'attendance.holiday_worked_days', 'attendance.weekly_off_worked_days'], $handoff);

        $this->assertSame(['attendance.holiday_worked_days' => 2, 'attendance.non_working_days' => 3, 'attendance.weekly_off_worked_days' => 1], $taken);
    }

    /**
     * ATT-CALC-LOGIC-13 (strict freshness, Option B): historical versions without a day kind
     * block finalization. One is recalculated and gets its day kind; the other is decided by
     * an approved status correction, which keeps the unknown day kind (corrections are never
     * recalculated). Payroll intake never infers it: runs that declare worked holiday or
     * weekly-off days are refused for that day, and other runs are accepted.
     */
    public function test_a_worked_non_working_day_without_any_day_kind_is_refused_only_for_runs_that_declare_worked_days(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Payroll Fact Refusal');
        foreach (['2026-09-02T09:00:00', '2026-09-02T18:00:00', '2026-09-04T10:00:00', '2026-09-04T14:00:00'] as $at) {
            $this->punchAt($f, $at.'+06:00');
        }
        $this->calculateDays($f, ['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04']);
        $holidayCopy = $this->withoutDayKind($f, '2026-09-02', false);
        $weeklyOffCopy = $this->withoutDayKind($f, '2026-09-04', false);
        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-04'])->assertCreated()->json('period.id');

        $refused = implode(' ', $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()->json('errors.period_state'));
        $this->assertStringContainsString('2 employee-days are out of date', $refused);
        $this->assertStringContainsString('2026-09-02 (Day type)', $refused);
        $this->assertStringContainsString('2026-09-04 (Day type)', $refused);

        $recalculated = $this->recalculateHistoricalDay('2026-09-02');
        $this->assertSame([$holidayCopy->id, 'holiday', 'HW'], [$recalculated->previous_version_id, $recalculated->day_kind, $recalculated->status_code]);
        $this->approveCorrection($f, $operator, '2026-09-04', 'OW');
        $corrected = $this->currentVersion($f, '2026-09-04');
        $this->assertSame(['correction', $weeklyOffCopy->id, null, null], [$corrected->generation_kind, $corrected->previous_version_id, $corrected->day_kind, $corrected->getAttribute('approved_non_working_outcome')]);
        $this->assertSame([null, null], [$holidayCopy->fresh()->day_kind, $weeklyOffCopy->fresh()->day_kind]);

        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $first = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');

        [, $plain] = $this->takeInputs('2026-09-01', '2026-09-04', ['attendance.day_count', 'attendance.non_working_days', 'attendance.late_days', 'attendance.early_seconds'], $first);
        $this->assertSame(['attendance.day_count' => 4, 'attendance.early_seconds' => 0, 'attendance.late_days' => 0, 'attendance.non_working_days' => 2], $plain);

        $this->postJson('/api/attendance/periods/'.$period.'/reopen', ['reason' => 'Synthetic day-kind check'])->assertOk();
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $second = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');
        $payrollPeriod = PayrollPeriod::query()->where('company_id', $f['company']->id)->sole();
        $declared = $this->postJson('/api/payroll/periods/'.$payrollPeriod->id.'/runs', ['input_keys' => ['attendance.holiday_worked_days']])->assertCreated()->json('id');
        $this->postJson('/api/payroll/runs/'.$declared.'/attendance', ['attendance_payroll_handoff_id' => $second])
            ->assertStatus(422)
            ->assertJsonPath('errors.attendance_payroll_handoff_id.0', '1 worked non-working days in this handoff have no recorded day kind, so holiday and weekly-off work cannot be counted.');
        $this->assertSame(0, PayrollRunAttendanceInput::query()->where('payroll_run_id', $declared)->count());
        $this->assertNull(PayrollRun::query()->find($declared)?->attendance_payroll_handoff_id);
    }

    public function test_approved_corrections_on_non_working_days_keep_the_outcome_recorded_at_approval(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Correction Outcomes');
        foreach (['2026-09-03', '2026-09-05', '2026-09-06', '2026-09-07'] as $date) {
            AttendanceCalendarDay::query()->create(['company_id' => $f['company']->id, 'calendar_date' => $date, 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        }
        foreach (['2026-09-03T10:00:00', '2026-09-03T10:30:00', '2026-09-04T10:00:00', '2026-09-04T14:00:00', '2026-09-05T10:00:00', '2026-09-05T14:00:00'] as $at) {
            $this->punchAt($f, $at.'+06:00');
        }
        $this->calculateDays($f, ['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05', '2026-09-06', '2026-09-07', '2026-09-08']);
        $corrections = ['2026-09-02' => 'HW', '2026-09-03' => 'H', '2026-09-04' => 'O', '2026-09-05' => 'OD', '2026-09-06' => 'OD', '2026-09-07' => 'HW'];
        foreach ($corrections as $date => $status) {
            $this->approveCorrection($f, $operator, $date, $status);
        }

        $this->assertSame(
            ['2026-09-02' => 'worked', '2026-09-03' => 'not_worked', '2026-09-04' => 'not_worked', '2026-09-05' => 'unspecified', '2026-09-06' => 'unspecified', '2026-09-07' => 'worked'],
            collect(array_keys($corrections))->mapWithKeys(fn (string $date): array => [$date => $this->currentVersion($f, $date)->approved_non_working_outcome])->all(),
        );
        $applied = AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', 'attendance_correction_applied')->where('subject_id', $this->currentVersion($f, '2026-09-02')->correction_id)->sole();
        $this->assertSame('worked', $applied->new_value['approved_non_working_outcome']);
        $this->asCorrectionWithoutOutcome($f, '2026-09-07');
        AttendancePolicy::query()->where('company_id', $f['company']->id)->update(['holiday_status_code' => 'HW', 'holiday_attended_status_code' => 'H', 'non_working_status_code' => 'OW', 'non_working_attended_status_code' => 'O']);
        $this->assertSame('not_worked', AttendancePolicy::query()->where('company_id', $f['company']->id)->sole()->nonWorkingOutcome('holiday', 'HW'));

        $report = $this->getJson('/api/attendance/report?from=2026-09-01&to=2026-09-08')->assertOk();
        $unspecified = 'The approved status is not a holiday or weekly-off attendance code; worked status comes from punch evidence.';
        $noPunches = ' There is no punch evidence, so the day counts as not worked.';
        $this->assertSame([
            ['2026-09-02', 'holiday', 'HW', 'worked', false, true, null],
            ['2026-09-03', 'holiday', 'H', 'not_worked', true, false, null],
            ['2026-09-04', 'weekly_off', 'O', 'not_worked', true, false, null],
            ['2026-09-05', 'holiday', 'OD', 'unspecified', true, true, $unspecified],
            ['2026-09-06', 'holiday', 'OD', 'unspecified', false, false, $unspecified.$noPunches],
            ['2026-09-07', 'holiday', 'HW', null, false, false, 'Approved before correction outcomes were recorded; worked status comes from punch evidence.'.$noPunches],
        ], collect($report->json('non_working_correction_review'))->map(fn (array $row): array => [$row['work_date'], $row['day_kind'], $row['status_code'], $row['approved_non_working_outcome'], $row['punch_evidence'], $row['treated_as_worked'], $row['warning']])->all());
        $this->assertSame(['2026-09-03', '2026-09-04', '2026-09-05'], array_column($report->json('non_working_attendance_review'), 'work_date'));

        [, $handoff] = $this->handOffPeriod('2026-09-01', '2026-09-08');
        [, $taken] = $this->takeInputs('2026-09-01', '2026-09-08', ['attendance.non_working_days', 'attendance.holiday_worked_days', 'attendance.weekly_off_worked_days'], $handoff);
        $this->assertSame(['attendance.holiday_worked_days' => 2, 'attendance.non_working_days' => 6, 'attendance.weekly_off_worked_days' => 0], $taken);

        [$other] = $this->factsFixture('Synthetic Other Outcomes');
        $this->assertSame([], $this->getJson('/api/attendance/report?from=2026-09-01&to=2026-09-08')->assertOk()->json('non_working_correction_review'));
        $this->assertNotSame($other['company']->id, $f['company']->id);
    }

    public function test_an_approved_missing_in_punch_on_a_holiday_counts_as_worked_and_is_listed_for_review(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Holiday Missing In', ['missing_punch_requests' => true]);
        $reviewer = $this->member($f['company']);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $reviewer->id, 'company_id' => $f['company']->id, 'action_key' => AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, 'authorized_at' => now()]);
        $this->actAs($operator, $f['company']);
        $this->calculateDays($f, ['2026-09-01', '2026-09-02']);
        $request = $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $f['employee']->id, 'work_date' => '2026-09-02', 'punch_side' => 'in', 'requested_event_at' => '2026-09-02T09:00:00+06:00', 'reason' => 'Synthetic holiday duty'])->assertCreated()->json('id');
        $this->actAs($reviewer, $f['company']);
        $this->postJson('/api/attendance/missing-punch-requests/'.$request.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actAs($operator, $f['company']);

        $holiday = $this->currentVersion($f, '2026-09-02');
        $this->assertSame(['missing_punch', 'holiday', 'HW', $request, null, null], [$holiday->generation_kind, $holiday->day_kind, $holiday->status_code, $holiday->override_in_request_id, $holiday->selected_in_event_id, $holiday->approved_non_working_outcome]);
        $report = $this->getJson('/api/attendance/report?from=2026-09-01&to=2026-09-02')->assertOk();
        $this->assertSame([['2026-09-02', 'HW', $request]], collect($report->json('non_working_attendance_review'))->map(fn (array $row): array => [$row['work_date'], $row['status_code'], $row['override_in_request_id']])->all());
        $this->assertSame([], $report->json('non_working_correction_review'));

        [, $handoff] = $this->handOffPeriod('2026-09-01', '2026-09-02');
        [, $taken] = $this->takeInputs('2026-09-01', '2026-09-02', ['attendance.non_working_days', 'attendance.holiday_worked_days'], $handoff);
        $this->assertSame(['attendance.holiday_worked_days' => 1, 'attendance.non_working_days' => 1], $taken);
    }

    public function test_a_holiday_added_over_approved_leave_and_then_corrected_counts_no_leave_and_leaves_the_balance_alone(): void
    {
        [$f, $operator] = $this->factsFixture('Synthetic Leave Holiday Overlap');
        $leave = $this->approveLeave($f, $operator, '2026-09-03', 'full');
        $movements = LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count();
        $chargeable = LeaveRequestDay::query()->where('leave_request_id', $leave)->where('chargeable', true)->where('active', true)->count();
        AttendanceCalendarDay::query()->create(['company_id' => $f['company']->id, 'calendar_date' => '2026-09-03', 'day_kind' => 'holiday', 'name' => 'Synthetic late holiday']);
        $this->calculateDays($f, ['2026-09-03']);
        $this->approveCorrection($f, $operator, '2026-09-03', 'OD');

        $corrected = $this->currentVersion($f, '2026-09-03');
        $this->assertSame(['correction', 'holiday', 'OD', 'unspecified', null], [$corrected->generation_kind, $corrected->day_kind, $corrected->status_code, $corrected->approved_non_working_outcome, $corrected->leave_request_id]);
        $report = $this->getJson('/api/attendance/report?from=2026-09-03&to=2026-09-03')->assertOk();
        $this->assertSame([0, 1], [$report->json('totals.leave'), $report->json('totals.non_working')]);
        $this->assertSame([['leave_on_non_working_day', $leave]], collect($report->json('leave_review'))->map(fn (array $row): array => [$row['kind'], $row['leave_request_id']])->all());
        $this->assertCount(1, $report->json('non_working_correction_review'));

        [, $handoff] = $this->handOffPeriod('2026-09-03', '2026-09-03');
        [, $taken] = $this->takeInputs('2026-09-03', '2026-09-03', ['attendance.leave_days', 'attendance.non_working_days', 'attendance.holiday_worked_days'], $handoff);
        $this->assertSame(['attendance.holiday_worked_days' => 0, 'attendance.leave_days' => 0, 'attendance.non_working_days' => 1], $taken);
        $this->assertSame('approved', LeaveRequest::query()->find($leave)?->state);
        $this->assertSame($movements, LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count());
        $this->assertSame($chargeable, LeaveRequestDay::query()->where('leave_request_id', $leave)->where('chargeable', true)->where('active', true)->count());
    }

    public function test_an_overnight_shift_belongs_to_the_date_it_starts(): void
    {
        [$f] = $this->factsFixture('Synthetic Night Boundary', [], ['start' => '22:00', 'end' => '06:00', 'crosses_midnight' => true, 'split' => 240]);
        foreach (['2026-09-03T22:00:00', '2026-09-04T06:00:00', '2026-09-04T22:00:00', '2026-09-05T06:00:00'] as $at) {
            $this->punchAt($f, $at.'+06:00');
        }
        $this->calculateDays($f, ['2026-09-03', '2026-09-04']);

        $this->assertSame([['working', 'P'], ['weekly_off', 'OW']], [[$this->currentVersion($f, '2026-09-03')->day_kind, $this->currentVersion($f, '2026-09-03')->status_code], [$this->currentVersion($f, '2026-09-04')->day_kind, $this->currentVersion($f, '2026-09-04')->status_code]]);
        [, $handoff] = $this->handOffPeriod('2026-09-03', '2026-09-04');
        [, $taken] = $this->takeInputs('2026-09-03', '2026-09-04', ['attendance.present_days', 'attendance.non_working_days', 'attendance.weekly_off_worked_days', 'attendance.holiday_worked_days'], $handoff);
        $this->assertSame(['attendance.holiday_worked_days' => 0, 'attendance.non_working_days' => 1, 'attendance.present_days' => 1, 'attendance.weekly_off_worked_days' => 1], $taken);
    }

    /**
     * The leave fixture with holiday and weekly-off codes, a 300-second grace, a
     * 600-second early threshold, roster precedence and status corrections.
     *
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $options
     * @return array{0: array<string, mixed>, 1: User}
     */
    private function factsFixture(string $name, array $policy = [], array $options = []): array
    {
        $f = $this->fixture($name, '10', 1, $options + ['policy' => $policy + [
            'shift_winner' => 'hybrid',
            'grace_seconds' => 300,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 600,
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
            'holiday_status_code' => 'H',
            'holiday_attended_status_code' => 'HW',
            'correction_fields' => 'status_code',
        ]]);
        $operator = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::REOPEN_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD, AttendancePayrollActionGrant::CONSUME_HANDOFF, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        $this->actAs($operator, $f['company']);

        return [$f, $operator];
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approveLeave(array $f, User $operator, string $date, string $portion): string
    {
        $this->actAs($f['employee_user'], $f['company']);
        $leave = $this->submit($f, ['start_date' => $date, 'end_date' => $date, 'day_portion' => $portion])->assertCreated()->json('id');
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($leave, 'approved')->assertOk();
        $this->actAs($operator, $f['company']);

        return $leave;
    }

    /**
     * Stands in for a correction approved before outcomes were recorded: a copy of
     * the current correction without its outcome becomes the current result.
     *
     * @param  array<string, mixed>  $f
     */
    private function asCorrectionWithoutOutcome(array $f, string $date): AttendanceDayResultVersion
    {
        $current = $this->currentVersion($f, $date);
        $copy = AttendanceDayResultVersion::query()->create([
            'company_id' => $current->company_id,
            'employee_id' => $current->employee_id,
            'work_date' => $date,
            'shift_version_id' => $current->shift_version_id,
            'status_code' => $current->status_code,
            'incomplete' => $current->incomplete,
            'late_seconds' => $current->late_seconds,
            'early_seconds' => $current->early_seconds,
            'selected_in_event_id' => $current->selected_in_event_id,
            'selected_out_event_id' => $current->selected_out_event_id,
            'generation_kind' => 'correction',
            'correction_id' => $current->correction_id,
            'previous_version_id' => $current->id,
            'calculated_at' => now()->utc(),
            'day_kind' => $current->day_kind,
        ]);
        DB::table('attendance_day_results')->where('company_id', $current->company_id)->where('employee_id', $current->employee_id)->whereDate('work_date', $date)->update(['current_version_id' => $copy->id]);

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approveCorrection(array $f, User $operator, string $date, string $status): void
    {
        $correction = $this->postJson('/api/attendance/corrections', ['employee_id' => $f['employee']->id, 'work_date' => $date, 'status_code' => $status, 'reason' => 'Synthetic correction'])->assertCreated()->json('id');
        $checker = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $checker->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);
        $this->actAs($checker, $f['company']);
        $this->postJson('/api/attendance/corrections/'.$correction.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actAs($operator, $f['company']);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function punchAt(array $f, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($f['company']->id, [
            'employee_id' => $f['employee']->id,
            'identity_value' => $f['employee']->employee_code,
            'source_name' => 'synthetic payroll facts test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<string>  $dates
     */
    private function calculateDays(array $f, array $dates): void
    {
        foreach ($dates as $date) {
            app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, $date);
        }
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function currentVersion(array $f, string $date): AttendanceDayResultVersion
    {
        $id = DB::table('attendance_day_results')->where('company_id', $f['company']->id)->where('employee_id', $f['employee']->id)->whereDate('work_date', $date)->value('current_version_id');

        return AttendanceDayResultVersion::query()->findOrFail($id);
    }

    /**
     * ATT-CALC-LOGIC-13: brings one historical day up to date through the authorized
     * recalculation workflow (preview, then execute with its token and a reason).
     */
    private function recalculateHistoricalDay(string $date): AttendanceDayResultVersion
    {
        $preview = $this->postJson('/api/attendance/recalculations/preview', ['from' => $date, 'to' => $date])->assertOk();
        $this->assertSame('change', $preview->json('days.0.outcome'));
        $this->assertContains('Day type', $preview->json('days.0.reasons'));
        $run = $this->postJson('/api/attendance/recalculations', ['from' => $date, 'to' => $date, 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic historical day type update'])->assertOk();
        $this->assertSame(1, $run->json('counts.recalculated'));

        return AttendanceDayResultVersion::query()->findOrFail($run->json('recalculated.0.version_id'));
    }

    /**
     * Stands in for a version recorded before day kinds were kept: a copy of the
     * current version without its day kind becomes the current result.
     *
     * @param  array<string, mixed>  $f
     */
    private function withoutDayKind(array $f, string $date, bool $keepHistory): AttendanceDayResultVersion
    {
        $current = $this->currentVersion($f, $date);
        $copy = AttendanceDayResultVersion::query()->create([
            'company_id' => $current->company_id,
            'employee_id' => $current->employee_id,
            'work_date' => $date,
            'shift_version_id' => $current->shift_version_id,
            'status_code' => $current->status_code,
            'incomplete' => $current->incomplete,
            'late_seconds' => $current->late_seconds,
            'early_seconds' => $current->early_seconds,
            'selected_in_event_id' => $current->selected_in_event_id,
            'selected_out_event_id' => $current->selected_out_event_id,
            'generation_kind' => 'calculated',
            'previous_version_id' => $keepHistory ? $current->id : null,
            'calculated_at' => now()->utc(),
            'day_kind' => null,
        ]);
        DB::table('attendance_day_results')->where('company_id', $current->company_id)->where('employee_id', $current->employee_id)->whereDate('work_date', $date)->update(['current_version_id' => $copy->id]);

        return $copy;
    }

    /**
     * Opens, finalizes and hands off the period as the signed-in operator.
     *
     * @return array{0: string, 1: string} The attendance period id and the handoff id.
     */
    private function handOffPeriod(string $from, string $to): array
    {
        $period = $this->postJson('/api/attendance/periods', ['period_start' => $from, 'period_end' => $to])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();

        return [$period, $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id')];
    }

    /**
     * @param  list<string>  $keys
     * @return array{0: string, 1: array<string, int>} The run id and its copied inputs.
     */
    private function takeInputs(string $from, string $to, array $keys, string $handoff): array
    {
        $payrollPeriod = $this->postJson('/api/payroll/periods', ['period_start' => $from, 'period_end' => $to, 'label' => 'Synthetic facts slice'])->assertCreated()->json('id');
        $run = $this->postJson('/api/payroll/periods/'.$payrollPeriod.'/runs', ['input_keys' => $keys])->assertCreated()->json('id');
        $taken = $this->postJson('/api/payroll/runs/'.$run.'/attendance', ['attendance_payroll_handoff_id' => $handoff])->assertCreated();

        return [$run, collect($taken->json('attendance_inputs'))->pluck('copied_value', 'input_key')->sortKeys()->all()];
    }

    /**
     * Two synthetic employees over two days: one present (one day 600 seconds late),
     * one with no punches.
     *
     * @return array{company: Company, user: User, period: string, handoff: string, present: Employee, absent: Employee}
     */
    private function handedOffPeriod(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::REOPEN_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD, AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, AttendancePayrollActionGrant::CONSUME_HANDOFF] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'Day', 'source_system' => 'synthetic_attendance_test']);
        ShiftVersion::query()->create([
            'company_id' => $company->id,
            'shift_id' => $shift->id,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'crosses_midnight' => false,
            'effective_from' => '2026-01-01',
            'source_system' => 'synthetic_attendance_test',
        ]);
        $employees = [];
        foreach (['SYN-PAY-PRESENT', 'SYN-PAY-ABSENT'] as $code) {
            $employees[$code] = Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]);
            ShiftAssignmentCandidate::query()->create([
                'company_id' => $company->id,
                'employee_id' => $employees[$code]->id,
                'shift_id' => $shift->id,
                'candidate_kind' => 'default',
                'source_system' => 'synthetic_attendance_test',
            ]);
        }
        foreach (['2026-09-02T09:10:00+06:00', '2026-09-02T17:00:00+06:00', '2026-09-03T08:55:00+06:00', '2026-09-03T17:05:00+06:00'] as $eventAt) {
            app(PunchRecordingRegistry::class)->record($company->id, [
                'employee_id' => $employees['SYN-PAY-PRESENT']->id,
                'identity_value' => 'SYN-PAY-PRESENT',
                'source_name' => 'synthetic attendance test',
                'event_at' => $eventAt,
            ]);
        }
        foreach ($employees as $employee) {
            foreach (['2026-09-02', '2026-09-03'] as $date) {
                $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $date])->assertCreated();
            }
        }
        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-02', 'period_end' => '2026-09-03'])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $handoff = $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()->json('id');

        return ['company' => $company, 'user' => $user, 'period' => $period, 'handoff' => $handoff, 'present' => $employees['SYN-PAY-PRESENT'], 'absent' => $employees['SYN-PAY-ABSENT']];
    }
}
