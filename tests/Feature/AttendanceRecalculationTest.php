<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Attendance\AttendanceRecalculation;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceMissingPunchRequest;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-RECALC-01 on synthetic data: preview, stale-preview rejection, protected
 * days, version history, partial failures and limits.
 */
class AttendanceRecalculationTest extends EmployeeDatabaseTestCase
{
    public function test_the_preview_writes_nothing_and_execution_adds_linked_versions_with_an_audited_reason(): void
    {
        $setup = $this->company('Synthetic Recalc Run');
        $employee = $this->employee($setup, 'RC-1');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->punch($setup, $employee, '2026-09-01T09:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-01T18:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-02T09:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-02T18:00:00+06:00');
        $before = [$this->calculate($employee, '2026-09-01'), $this->calculate($employee, '2026-09-02')];
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $versions = AttendanceDayResultVersion::query()->count();
        $audits = AuditEvent::query()->count();

        $preview = $this->preview('2026-09-01', '2026-09-02')->assertOk();

        $this->assertSame(['selected' => 2, 'change' => 1, 'unchanged' => 1, 'blocked' => 0, 'error' => 0], $preview->json('totals'));
        $this->assertSame(['unchanged', 'change'], collect($preview->json('days'))->pluck('outcome')->all());
        $this->assertSame(['P', 'HW'], [$preview->json('days.1.current.status_code'), $preview->json('days.1.proposed.status_code')]);
        $this->assertContains('Status', $preview->json('days.1.reasons'));
        $this->assertContains('Day type', $preview->json('days.1.reasons'));
        $this->assertSame([$versions, $audits], [AttendanceDayResultVersion::query()->count(), AuditEvent::query()->count()]);

        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-01', 'to' => '2026-09-02', 'preview_token' => $preview->json('preview_token'), 'reason' => ' '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
        $run = $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-01', 'to' => '2026-09-02', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic holiday added'])->assertOk();

        $this->assertSame(['recalculated' => 1, 'skipped' => 1, 'blocked' => 0, 'failed' => 0], $run->json('counts'));
        $created = AttendanceDayResultVersion::query()->find($run->json('recalculated.0.version_id'));
        $this->assertSame([$before[1], 'HW', 'holiday', 'calculated'], [$created->previous_version_id, $created->status_code, $created->day_kind, $created->generation_kind]);
        $this->assertNotNull(AttendanceDayResultVersion::query()->find($before[1]));
        $this->assertNotNull($created->selected_in_event_id);
        $operation = AuditEvent::query()->where('action_kind', AuditEvent::ACTION_ATTENDANCE_RECALCULATION_COMPLETED)->sole();
        $this->assertSame([$run->json('operation_id'), 'Synthetic holiday added', 1], [$operation->subject_id, $operation->reason, $operation->new_value['counts']['recalculated']]);

        $this->assertSame(['selected' => 2, 'change' => 0, 'unchanged' => 2, 'blocked' => 0, 'error' => 0], $this->preview('2026-09-01', '2026-09-02')->json('totals'));
    }

    public function test_a_stale_preview_is_refused_and_nothing_is_written(): void
    {
        $setup = $this->company('Synthetic Recalc Stale');
        $employee = $this->employee($setup, 'RC-2');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->calculate($employee, '2026-09-02');
        $token = $this->preview('2026-09-02', '2026-09-02')->json('preview_token');
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $versions = AttendanceDayResultVersion::query()->count();

        $stale = $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-02', 'to' => '2026-09-02', 'preview_token' => $token, 'reason' => 'Synthetic'])
            ->assertStatus(409)
            ->assertJsonPath('stale', true)
            ->assertJsonPath('preview.days.0.outcome', 'change');

        $this->assertSame($versions, AttendanceDayResultVersion::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action_kind', AuditEvent::ACTION_ATTENDANCE_RECALCULATION_COMPLETED)->count());
        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-02', 'to' => '2026-09-02', 'preview_token' => $stale->json('preview.preview_token'), 'reason' => 'Synthetic'])
            ->assertOk()
            ->assertJsonPath('counts.recalculated', 1);
    }

    public function test_finalized_periods_approved_corrections_and_pending_requests_are_blocked(): void
    {
        $setup = $this->company('Synthetic Recalc Protected', ['correction_fields' => 'status_code']);
        $employee = $this->employee($setup, 'RC-3');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->punch($setup, $employee, '2026-09-04T09:00:00+06:00');
        foreach (['2026-08-31', '2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04'] as $date) {
            $this->calculate($employee, $date);
        }
        $approved = $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => '2026-09-01', 'status_code' => 'SL', 'reason' => 'Synthetic leave'])->assertCreated()->json('id');
        $operator = auth()->user();
        $checker = $this->signInFor($setup, false);
        PunchRecordingWriter::query()->insert(['user_id' => $checker->id, 'company_id' => $setup->id, 'authorized_at' => now()]);
        $this->postJson('/api/attendance/corrections/'.$approved.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actingAs($operator);
        $this->withSession([CompanyContext::SESSION_KEY => $setup->id]);
        $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'status_code' => 'SL', 'reason' => 'Synthetic pending'])->assertCreated();
        AttendanceMissingPunchRequest::query()->create([
            'company_id' => $setup->id,
            'employee_id' => $employee->id,
            'work_date' => '2026-09-04',
            'punch_side' => 'out',
            'requested_event_at' => '2026-09-04T12:00:00Z',
            'reason' => 'Synthetic pending missing punch',
            'request_state' => 'submitted',
            'requested_by_user_id' => auth()->id(),
            'requested_at' => now(),
            'result_version_id' => $this->currentVersion($employee, '2026-09-04'),
        ]);
        AttendancePeriod::query()->create(['company_id' => $setup->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        foreach (['2026-08-31', '2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04'] as $date) {
            AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => $date, 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        }
        $versions = AttendanceDayResultVersion::query()->count();

        $preview = $this->preview('2026-08-31', '2026-09-04')->assertOk();
        $days = collect($preview->json('days'))->keyBy('work_date');

        $this->assertSame(['blocked', 'blocked', 'blocked', 'change', 'blocked'], $days->pluck('outcome')->values()->all());
        $this->assertSame(['The attendance period is finalized.'], $days['2026-08-31']['reasons']);
        $this->assertSame(['An approved correction is the current result.'], $days['2026-09-01']['reasons']);
        $this->assertSame(['A correction is waiting for a decision.'], $days['2026-09-02']['reasons']);
        $this->assertSame(['A missing-punch request is waiting for review.'], $days['2026-09-04']['reasons']);
        $this->assertNull($days['2026-09-01']['proposed']);

        $run = $this->postJson('/api/attendance/recalculations', ['from' => '2026-08-31', 'to' => '2026-09-04', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic'])->assertOk();
        $this->assertSame(['recalculated' => 1, 'skipped' => 0, 'blocked' => 4, 'failed' => 0], $run->json('counts'));
        $this->assertSame('2026-09-03', $run->json('recalculated.0.work_date'));
        $this->assertSame($versions + 1, AttendanceDayResultVersion::query()->count());
        $this->assertSame('correction', AttendanceDayResultVersion::query()->find($this->currentVersion($employee, '2026-09-01'))->generation_kind);
    }

    public function test_a_failing_day_does_not_stop_the_others_and_a_retry_completes_it(): void
    {
        $setup = $this->company('Synthetic Recalc Partial');
        $shift = $this->shift($setup);
        $first = $this->employee($setup, 'RC-4');
        $second = $this->employee($setup, 'RC-5');
        $this->assign($setup, $first, $shift);
        $this->assign($setup, $second, $shift);
        $this->calculate($first, '2026-09-02');
        $this->calculate($second, '2026-09-02');
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $assignment = ShiftAssignmentCandidate::query()->where('employee_id', $second->id)->sole();
        $assignment->delete();

        $preview = $this->preview('2026-09-02', '2026-09-02')->assertOk();
        $byEmployee = collect($preview->json('days'))->keyBy('employee_id');
        $this->assertSame(['change', 'error'], [$byEmployee[$first->id]['outcome'], $byEmployee[$second->id]['outcome']]);
        $this->assertStringContainsString('no assigned shift to reference', $byEmployee[$second->id]['reasons'][0]);

        $run = $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-02', 'to' => '2026-09-02', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic'])->assertOk();
        $this->assertSame(['recalculated' => 1, 'skipped' => 0, 'blocked' => 0, 'failed' => 1], $run->json('counts'));
        $this->assertSame($second->id, $run->json('failed.0.employee_id'));

        $this->assign($setup, $second, $shift);
        $retry = $this->preview('2026-09-02', '2026-09-02');
        $this->assertSame(['change' => 1, 'unchanged' => 1], array_intersect_key($retry->json('totals'), ['change' => 0, 'unchanged' => 0]));
        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-02', 'to' => '2026-09-02', 'preview_token' => $retry->json('preview_token'), 'reason' => 'Synthetic retry'])
            ->assertOk()
            ->assertJsonPath('counts', ['recalculated' => 1, 'skipped' => 1, 'blocked' => 0, 'failed' => 0]);

        $this->expectException(ValidationException::class);
        app(AttendanceDayProcessor::class)->calculate($setup->id, $first->id, '2026-09-02', $this->currentVersion($second, '2026-09-02'));
    }

    public function test_published_rosters_win_and_drafts_are_ignored_when_recalculating(): void
    {
        $setup = $this->company('Synthetic Recalc Roster', ['shift_winner' => 'hybrid']);
        $employee = $this->employee($setup, 'RC-6');
        $general = $this->shift($setup);
        $late = $this->shift($setup, '11:00', '20:00');
        $this->assign($setup, $employee, $general);
        $this->calculate($employee, '2026-09-02');
        $this->calculate($employee, '2026-09-03');
        foreach (['2026-09-02' => 'published', '2026-09-03' => 'draft'] as $date => $state) {
            ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $late->id, 'candidate_kind' => 'roster', 'roster_work_date' => $date, 'roster_entry_kind' => 'shift', 'roster_state' => $state, 'published_by_user_id' => $state === 'published' ? auth()->id() : null, 'published_at' => $state === 'published' ? now() : null]);
        }
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);

        $days = collect($this->preview('2026-09-02', '2026-09-03')->json('days'))->keyBy('work_date');

        $this->assertSame(['change', ['Shift']], [$days['2026-09-02']['outcome'], $days['2026-09-02']['reasons']]);
        $this->assertSame([ShiftVersion::query()->where('shift_id', $late->id)->value('id'), 'working'], [$days['2026-09-02']['proposed']['shift_version_id'], $days['2026-09-02']['proposed']['day_kind']]);
        $this->assertSame('unchanged', $days['2026-09-03']['outcome']);
    }

    public function test_limits_company_isolation_and_permission_are_enforced(): void
    {
        $own = $this->company('Synthetic Recalc Own');
        $employee = $this->employee($own, 'RC-7');
        $this->assign($own, $employee, $this->shift($own));
        $this->calculate($employee, '2026-09-01');
        $this->calculate($employee, '2026-09-02');

        $this->preview('2026-09-01', '2026-10-02')->assertUnprocessable()->assertJsonValidationErrors(['to']);
        $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-02', 'to' => '2026-09-01'])->assertUnprocessable()->assertJsonValidationErrors(['to']);
        $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-01', 'to' => '2026-09-02', 'company_id' => $own->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $limited = app(AttendanceRecalculation::class);
        $limited->maxEmployeeDays = 1;
        $this->app->instance(AttendanceRecalculation::class, $limited);
        $this->preview('2026-09-01', '2026-09-02')->assertUnprocessable()->assertJsonValidationErrors(['work_date']);
        $this->preview('2026-09-01', '2026-09-01')->assertOk();
        $this->app->forgetInstance(AttendanceRecalculation::class);

        $this->company('Synthetic Recalc Other');
        $this->assertSame([], $this->preview('2026-09-01', '2026-09-02')->assertOk()->json('days'));
        $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-01', 'to' => '2026-09-02', 'employee_ids' => [$employee->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['employee_ids']);

        $ungranted = Company::query()->create(['company_name' => 'Synthetic Recalc Ungranted', 'status' => 'Active']);
        $this->signInFor($ungranted, false);
        $this->preview('2026-09-01', '2026-09-02')->assertForbidden();
        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-01', 'to' => '2026-09-02', 'preview_token' => str_repeat('a', 64), 'reason' => 'Synthetic'])->assertForbidden();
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
            'holiday_attended_status_code' => 'HW',
        ], $policy));

        return $company;
    }

    private function shift(Company $company, string $start = '09:00', string $end = '18:00'): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'Synthetic '.$start]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function assign(Company $company, Employee $employee, Shift $shift): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
    }

    private function employee(Company $company, string $code): Employee
    {
        return Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]);
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic recalculation test',
            'event_at' => $eventAt,
        ]);
    }

    private function calculate(Employee $employee, string $workDate): string
    {
        return $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('current_version_id');
    }

    private function currentVersion(Employee $employee, string $workDate): string
    {
        return $this->getJson('/api/attendance/day-results/'.$employee->id.'/'.$workDate)->assertOk()->json('current_version_id');
    }

    private function preview(string $from, string $to): TestResponse
    {
        return $this->postJson('/api/attendance/recalculations/preview', ['from' => $from, 'to' => $to]);
    }
}
