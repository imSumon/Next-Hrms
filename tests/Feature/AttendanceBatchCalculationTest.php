<?php

namespace Tests\Feature;

use App\Attendance\AttendanceBatchCalculation;
use App\Attendance\AttendanceDayProcessor;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceMissingPunchRequest;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-BATCH-01 on synthetic data: initial calculation of expected days that
 * have no result, with preview, stale-preview rejection and protected days.
 */
class AttendanceBatchCalculationTest extends EmployeeDatabaseTestCase
{
    public function test_the_preview_writes_nothing_and_processing_creates_only_missing_days(): void
    {
        $setup = $this->company('Synthetic Batch Run');
        $employee = $this->employee($setup, 'BT-1');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->punch($setup, $employee, '2026-09-01T09:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-01T18:00:00+06:00');
        $existing = $this->calculate($employee, '2026-09-02');
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-03', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-01-01']);
        $counts = [AttendanceDayResultVersion::query()->count(), AuditEvent::query()->count()];

        $preview = $this->preview('2026-09-01', '2026-09-04')->assertOk();

        $this->assertSame(['expected' => 4, 'ready' => 3, 'already_calculated' => 1, 'blocked' => 0, 'error' => 0], $preview->json('totals'));
        $this->assertSame([['2026-09-01', 'P'], ['2026-09-03', 'H'], ['2026-09-04', 'O']], collect($preview->json('days'))->map(fn (array $day): array => [$day['work_date'], $day['proposed']['status_code']])->all());
        $this->assertSame($counts, [AttendanceDayResultVersion::query()->count(), AuditEvent::query()->count()]);

        $this->execute('2026-09-01', '2026-09-04', $preview->json('preview_token'), ' ')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $run = $this->execute('2026-09-01', '2026-09-04', $preview->json('preview_token'), 'Synthetic September start')->assertOk();

        $this->assertSame(['processed' => 3, 'skipped' => 1, 'blocked' => 0, 'failed' => 0], $run->json('counts'));
        $created = AttendanceDayResultVersion::query()->whereIn('id', collect($run->json('processed'))->pluck('version_id'))->get();
        $this->assertSame([null], $created->pluck('previous_version_id')->unique()->values()->all());
        $this->assertSame(['calculated'], $created->pluck('generation_kind')->unique()->values()->all());
        $this->assertNotNull($created->first(fn (AttendanceDayResultVersion $version): bool => $version->work_date->toDateString() === '2026-09-01')->selected_in_event_id);
        $this->assertSame([$existing], AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-09-02')->pluck('id')->all());
        // Scoped to this synthetic company: other companies (for example the UAT data) keep their own batch events.
        $operation = AuditEvent::query()->where('company_id', $setup->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_BATCH_PROCESSED)->sole();
        $this->assertSame([$run->json('operation_id'), 'Synthetic September start', 3], [$operation->subject_id, $operation->reason, $operation->new_value['counts']['processed']]);

        $again = $this->preview('2026-09-01', '2026-09-04');
        $this->assertSame(['expected' => 4, 'ready' => 0, 'already_calculated' => 4, 'blocked' => 0, 'error' => 0], $again->json('totals'));
        $this->execute('2026-09-01', '2026-09-04', $again->json('preview_token'), 'Synthetic repeat')->assertOk()->assertJsonPath('counts', ['processed' => 0, 'skipped' => 4, 'blocked' => 0, 'failed' => 0]);
        $this->assertSame(4, AttendanceDayResult::query()->where('employee_id', $employee->id)->count());

        $this->expectException(ValidationException::class);
        app(AttendanceDayProcessor::class)->calculateInitial($setup->id, $employee->id, '2026-09-01');
    }

    public function test_a_stale_preview_is_refused_and_nothing_is_written(): void
    {
        $setup = $this->company('Synthetic Batch Stale');
        $employee = $this->employee($setup, 'BT-2');
        $this->assign($setup, $employee, $this->shift($setup));
        $token = $this->preview('2026-09-01', '2026-09-02')->json('preview_token');
        $this->calculate($employee, '2026-09-01');

        $stale = $this->execute('2026-09-01', '2026-09-02', $token, 'Synthetic')
            ->assertStatus(409)
            ->assertJsonPath('stale', true)
            ->assertJsonPath('preview.totals.already_calculated', 1);

        $this->assertSame(1, AttendanceDayResult::query()->where('employee_id', $employee->id)->count());
        $this->assertSame(0, AuditEvent::query()->where('company_id', $setup->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_BATCH_PROCESSED)->count());
        $this->execute('2026-09-01', '2026-09-02', $stale->json('preview.preview_token'), 'Synthetic')->assertOk()->assertJsonPath('counts.processed', 1);
    }

    public function test_finalized_periods_are_blocked_and_conflicted_days_are_left_untouched(): void
    {
        $setup = $this->company('Synthetic Batch Protected');
        $employee = $this->employee($setup, 'BT-3');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->punch($setup, $employee, '2026-09-01T09:00:00+06:00');
        $current = $this->calculate($employee, '2026-09-01');
        AttendanceMissingPunchRequest::query()->create([
            'company_id' => $setup->id,
            'employee_id' => $employee->id,
            'work_date' => '2026-09-01',
            'punch_side' => 'out',
            'requested_event_at' => '2026-09-01T12:00:00Z',
            'reason' => 'Synthetic approved missing punch',
            'request_state' => 'applied',
            'requested_by_user_id' => auth()->id(),
            'requested_at' => now(),
            'decided_by_user_id' => auth()->id(),
            'decided_at' => now(),
            'result_version_id' => $current,
        ]);
        $this->punch($setup, $employee, '2026-09-01T18:05:00+06:00');
        AttendancePeriod::query()->create(['company_id' => $setup->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $this->assertSame(['out'], app(AttendanceDayProcessor::class)->missingPunchConflicts($setup->id, $employee->id, '2026-09-01'));

        $preview = $this->preview('2026-08-30', '2026-09-01')->assertOk();
        $this->assertSame(['expected' => 3, 'ready' => 0, 'already_calculated' => 1, 'blocked' => 2, 'error' => 0], $preview->json('totals'));
        $this->assertSame(['The attendance period is finalized.'], $preview->json('days.0.reasons'));

        $this->execute('2026-08-30', '2026-09-01', $preview->json('preview_token'), 'Synthetic')->assertOk()->assertJsonPath('counts', ['processed' => 0, 'skipped' => 1, 'blocked' => 2, 'failed' => 0]);
        $this->assertSame(1, AttendanceDayResult::query()->where('employee_id', $employee->id)->count());
        $this->assertSame([$current], AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->pluck('id')->all());
    }

    public function test_published_rosters_and_the_calendar_decide_the_initial_result(): void
    {
        $setup = $this->company('Synthetic Batch Roster', ['shift_winner' => 'hybrid']);
        $employee = $this->employee($setup, 'BT-4');
        $general = $this->shift($setup);
        $late = $this->shift($setup, '11:00', '20:00');
        $this->assign($setup, $employee, $general);
        foreach (['2026-09-02' => 'published', '2026-09-03' => 'draft'] as $date => $state) {
            ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $late->id, 'candidate_kind' => 'roster', 'roster_work_date' => $date, 'roster_entry_kind' => 'shift', 'roster_state' => $state, 'published_by_user_id' => $state === 'published' ? auth()->id() : null, 'published_at' => $state === 'published' ? now() : null]);
            AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => $date, 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        }

        $days = collect($this->preview('2026-09-02', '2026-09-03')->json('days'))->keyBy('work_date');

        $this->assertSame([$this->versionOf($late), 'working'], [$days['2026-09-02']['proposed']['shift_version_id'], $days['2026-09-02']['proposed']['day_kind']]);
        $this->assertSame([$this->versionOf($general), 'holiday', 'H'], [$days['2026-09-03']['proposed']['shift_version_id'], $days['2026-09-03']['proposed']['day_kind'], $days['2026-09-03']['proposed']['status_code']]);

        $strict = $this->company('Synthetic Batch Strict', ['shift_winner' => 'roster']);
        $assigned = $this->employee($strict, 'BT-5');
        $unassigned = $this->employee($strict, 'BT-6');
        $this->assign($strict, $assigned, $this->shift($strict));
        AttendanceCalendarDay::query()->create(['company_id' => $strict->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $strictPreview = $this->preview('2026-09-01', '2026-09-02');
        $this->assertSame([[$assigned->id, '2026-09-02', 'ready']], collect($strictPreview->json('days'))->map(fn (array $day): array => [$day['employee_id'], $day['work_date'], $day['outcome']])->all());
        $this->assertNotContains($unassigned->id, collect($strictPreview->json('days'))->pluck('employee_id')->all());
    }

    public function test_a_failing_day_does_not_stop_the_others_and_a_retry_completes_it(): void
    {
        $setup = $this->company('Synthetic Batch Partial', ['non_working_status_code' => null, 'non_working_attended_status_code' => null]);
        $employee = $this->employee($setup, 'BT-7');
        $this->assign($setup, $employee, $this->shift($setup));
        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-01-01']);

        $preview = $this->preview('2026-09-03', '2026-09-04')->assertOk();
        $this->assertSame(['ready', 'error'], collect($preview->json('days'))->pluck('outcome')->all());
        $this->assertSame(['The company policy has no status for a non-working day.'], $preview->json('days.1.reasons'));
        $this->execute('2026-09-03', '2026-09-04', $preview->json('preview_token'), 'Synthetic')->assertOk()->assertJsonPath('counts', ['processed' => 1, 'skipped' => 0, 'blocked' => 0, 'failed' => 1]);

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['non_working_status_code' => 'O']);
        $retry = $this->preview('2026-09-03', '2026-09-04');
        $this->assertSame(['expected' => 2, 'ready' => 1, 'already_calculated' => 1, 'blocked' => 0, 'error' => 0], $retry->json('totals'));
        $this->execute('2026-09-03', '2026-09-04', $retry->json('preview_token'), 'Synthetic retry')->assertOk()->assertJsonPath('counts', ['processed' => 1, 'skipped' => 1, 'blocked' => 0, 'failed' => 0]);
    }

    public function test_limits_company_isolation_and_permission_are_enforced(): void
    {
        $limited = app(AttendanceBatchCalculation::class);
        $limited->maxEmployeeDays = 1;
        $this->app->instance(AttendanceBatchCalculation::class, $limited);
        $own = $this->company('Synthetic Batch Own');
        $employee = $this->employee($own, 'BT-8');
        $this->assign($own, $employee, $this->shift($own));

        $this->preview('2026-09-01', '2026-10-02')->assertUnprocessable()->assertJsonValidationErrors(['to']);
        $this->preview('2026-09-01', '2026-09-02')->assertUnprocessable()->assertJsonValidationErrors(['work_date']);
        $this->preview('2026-09-01', '2026-09-01')->assertOk()->assertJsonPath('totals.ready', 1);
        $this->app->forgetInstance(AttendanceBatchCalculation::class);

        $this->company('Synthetic Batch Other');
        $this->assertSame([], $this->preview('2026-09-01', '2026-09-02')->assertOk()->json('days'));
        $this->postJson('/api/attendance/batches/preview', ['from' => '2026-09-01', 'to' => '2026-09-02', 'employee_ids' => [$employee->id]])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids']);

        $ungranted = Company::query()->create(['company_name' => 'Synthetic Batch Ungranted', 'status' => 'Active']);
        $this->signInFor($ungranted, false);
        $this->preview('2026-09-01', '2026-09-02')->assertForbidden();
        $this->execute('2026-09-01', '2026-09-02', str_repeat('a', 64), 'Synthetic')->assertForbidden();
        $this->assertSame(0, AttendanceDayResult::query()->where('employee_id', $employee->id)->count());
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function company(string $name, array $policy = []): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePolicy::query()->create(array_merge([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
            'holiday_status_code' => 'H',
        ], $policy));

        return $company;
    }

    private function shift(Company $company, string $start = '09:00', string $end = '18:00'): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'Synthetic '.$start]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function versionOf(Shift $shift): string
    {
        return ShiftVersion::query()->where('shift_id', $shift->id)->value('id');
    }

    private function assign(Company $company, Employee $employee, Shift $shift): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic batch test',
            'event_at' => $eventAt,
        ]);
    }

    private function calculate(Employee $employee, string $workDate): string
    {
        return $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('current_version_id');
    }

    private function preview(string $from, string $to): TestResponse
    {
        return $this->postJson('/api/attendance/batches/preview', ['from' => $from, 'to' => $to]);
    }

    private function execute(string $from, string $to, string $token, string $reason): TestResponse
    {
        return $this->postJson('/api/attendance/batches', ['from' => $from, 'to' => $to, 'preview_token' => $token, 'reason' => $reason]);
    }
}
