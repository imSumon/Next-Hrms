<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePeriodEvent;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * PROTECT-01A: finalization refuses calculated days that no longer match a
 * fresh calculation, never touches approved corrections, and writes nothing
 * when it refuses.
 */
class AttendanceFinalizeFreshnessTest extends EmployeeDatabaseTestCase
{
    public function test_a_roster_published_after_calculation_blocks_finalize_until_recalculated(): void
    {
        $setup = $this->company('Synthetic Fresh Roster', ['shift_winner' => 'hybrid']);
        $employee = $this->employee($setup, 'FR-1');
        $this->assign($setup, $employee, $this->shift($setup));
        $late = $this->shift($setup, '11:00', '20:00');
        $this->punch($setup, $employee, '2026-09-01T09:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-01T18:00:00+06:00');
        $this->calculate($employee, '2026-09-01');
        $this->roster($setup, $employee, $late, '2026-09-01', 'published');
        $periodId = $this->openPeriod('2026-09-01', '2026-09-01');
        $counts = $this->writeCounts();

        $refused = $this->finalize($periodId)->assertStatus(422);

        $message = $refused->json('errors.period_state.0');
        $this->assertStringStartsWith('1 employee-days are out of date', $message);
        $this->assertStringContainsString('SYN-FR-1 2026-09-01 (', $message);
        $this->assertStringContainsString('Shift', $message);
        $this->assertNothingWritten($periodId, $counts);

        $preview = $this->postJson('/api/attendance/recalculations/preview', ['from' => '2026-09-01', 'to' => '2026-09-01'])->assertOk();
        $this->postJson('/api/attendance/recalculations', ['from' => '2026-09-01', 'to' => '2026-09-01', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic roster published'])
            ->assertOk()
            ->assertJsonPath('counts.recalculated', 1);
        $this->finalize($periodId)->assertOk()->assertJsonPath('period.period_state', 'finalized');
    }

    public function test_a_late_punch_that_changes_the_result_blocks_and_one_that_changes_nothing_does_not(): void
    {
        $setup = $this->company('Synthetic Fresh Punch');
        $employee = $this->employee($setup, 'FR-2');
        $this->assign($setup, $employee, $this->shift($setup));
        $this->punch($setup, $employee, '2026-09-01T09:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-01T18:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-02T09:00:00+06:00');
        $this->calculate($employee, '2026-09-01');
        $this->calculate($employee, '2026-09-02');
        $periodId = $this->openPeriod('2026-09-01', '2026-09-02');

        // A middle punch does not change first-and-last selection.
        $this->punch($setup, $employee, '2026-09-01T12:00:00+06:00');
        // A delayed out punch completes an incomplete day.
        $this->punch($setup, $employee, '2026-09-02T18:00:00+06:00');
        $counts = $this->writeCounts();

        $refused = $this->finalize($periodId)->assertStatus(422);

        $this->assertSame(1, count($refused->json('errors.period_state')));
        $message = $refused->json('errors.period_state.0');
        $this->assertStringStartsWith('1 employee-days are out of date', $message);
        $this->assertStringContainsString('2026-09-02', $message);
        $this->assertStringNotContainsString('2026-09-01', $message);
        $this->assertStringContainsString('Selected punches', $message);
        $this->assertNothingWritten($periodId, $counts);
    }

    public function test_calendar_changes_and_unresolvable_schedules_are_reported_separately(): void
    {
        $setup = $this->company('Synthetic Fresh Calendar');
        $shift = $this->shift($setup);
        $holiday = $this->employee($setup, 'FR-3');
        $removed = $this->employee($setup, 'FR-4');
        $this->assign($setup, $holiday, $shift);
        $this->assign($setup, $removed, $shift);
        $this->calculate($holiday, '2026-09-02');
        $this->calculate($removed, '2026-09-02');
        $periodId = $this->openPeriod('2026-09-02', '2026-09-02');
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        ShiftAssignmentCandidate::query()->where('employee_id', $removed->id)->sole()->delete();
        $counts = $this->writeCounts();

        $blockers = $this->finalize($periodId)->assertStatus(422)->json('errors.period_state');

        $this->assertCount(2, $blockers);
        $this->assertStringStartsWith('1 employee-days are out of date', $blockers[0]);
        $this->assertStringContainsString('SYN-FR-3 2026-09-02 (', $blockers[0]);
        $this->assertStringContainsString('Day type', $blockers[0]);
        $this->assertStringStartsWith('1 employee-days can no longer be evaluated', $blockers[1]);
        $this->assertStringContainsString('SYN-FR-4 2026-09-02', $blockers[1]);
        $this->assertNothingWritten($periodId, $counts);
    }

    public function test_an_approved_correction_is_never_changed_and_its_conflict_is_recorded_for_review(): void
    {
        $setup = $this->company('Synthetic Fresh Correction', ['correction_fields' => 'status_code']);
        $employee = $this->employee($setup, 'FR-5');
        $this->assign($setup, $employee, $this->shift($setup));
        foreach (['2026-09-01', '2026-09-02'] as $date) {
            $this->punch($setup, $employee, $date.'T09:00:00+06:00');
            $this->punch($setup, $employee, $date.'T18:00:00+06:00');
            $this->calculate($employee, $date);
        }
        $this->approveCorrection($setup, $employee, '2026-09-01');
        $this->approveCorrection($setup, $employee, '2026-09-02');
        $correctionVersion = $this->currentVersion($employee, '2026-09-01');
        $periodId = $this->openPeriod('2026-09-01', '2026-09-02');
        // Inputs change after HR corrected 1 September; 2 September is untouched.
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-01', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $versions = AttendanceDayResultVersion::query()->where('company_id', $setup->id)->count();

        $this->finalize($periodId)->assertOk()->assertJsonPath('period.period_state', 'finalized');

        $this->assertSame($correctionVersion, $this->currentVersion($employee, '2026-09-01'));
        $this->assertSame('correction', AttendanceDayResultVersion::query()->find($correctionVersion)->generation_kind);
        $this->assertSame($versions, AttendanceDayResultVersion::query()->where('company_id', $setup->id)->count());
        $audit = AuditEvent::query()->where('subject_id', $periodId)->where('action_kind', 'attendance_period_finalized')->sole();
        $conflicts = $audit->new_value['correction_conflicts'];
        $this->assertCount(1, $conflicts);
        $this->assertSame([$employee->id, '2026-09-01'], [$conflicts[0]['employee_id'], $conflicts[0]['work_date']]);
        $this->assertContains('Day type', $conflicts[0]['changes']);
    }

    public function test_drafts_and_another_companys_stale_days_do_not_block(): void
    {
        $other = $this->company('Synthetic Fresh Other');
        $otherEmployee = $this->employee($other, 'FR-6');
        $this->assign($other, $otherEmployee, $this->shift($other));
        $this->calculate($otherEmployee, '2026-09-01');
        AttendanceCalendarDay::query()->create(['company_id' => $other->id, 'calendar_date' => '2026-09-01', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);

        $own = $this->company('Synthetic Fresh Own', ['shift_winner' => 'hybrid']);
        $employee = $this->employee($own, 'FR-7');
        $this->assign($own, $employee, $this->shift($own));
        $this->calculate($employee, '2026-09-01');
        $this->roster($own, $employee, $this->shift($own, '11:00', '20:00'), '2026-09-01', 'draft');
        $periodId = $this->openPeriod('2026-09-01', '2026-09-01');

        $this->finalize($periodId)->assertOk()->assertJsonPath('period.period_state', 'finalized');
        $audit = AuditEvent::query()->where('subject_id', $periodId)->where('action_kind', 'attendance_period_finalized')->sole();
        $this->assertSame([], $audit->new_value['correction_conflicts']);
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function company(string $name, array $policy = []): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        $this->grantWriter($company, $user);
        foreach ([AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::REOPEN_PERIOD] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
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

    private function grantWriter(Company $company, User $user): void
    {
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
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

    private function roster(Company $company, Employee $employee, Shift $shift, string $date, string $state): void
    {
        ShiftAssignmentCandidate::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'candidate_kind' => 'roster',
            'roster_work_date' => $date,
            'roster_entry_kind' => 'shift',
            'roster_state' => $state,
            'published_by_user_id' => $state === 'published' ? auth()->id() : null,
            'published_at' => $state === 'published' ? now() : null,
        ]);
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
            'source_name' => 'synthetic freshness test',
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

    private function approveCorrection(Company $company, Employee $employee, string $workDate): void
    {
        $id = $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => $workDate, 'status_code' => 'SL', 'reason' => 'Synthetic correction'])->assertCreated()->json('id');
        $operator = auth()->user();
        $checker = $this->signInFor($company, false);
        $this->grantCorrectionDecision($company, $checker);
        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'approved'])->assertOk();
        $this->actingAs($operator);
        $this->withSession([CompanyContext::SESSION_KEY => $company->id]);
    }

    private function openPeriod(string $from, string $to): string
    {
        return $this->postJson('/api/attendance/periods', ['period_start' => $from, 'period_end' => $to])->assertCreated()->json('period.id');
    }

    private function finalize(string $periodId): TestResponse
    {
        return $this->postJson('/api/attendance/periods/'.$periodId.'/finalize');
    }

    /**
     * @return array{events: int, audits: int, versions: int}
     */
    private function writeCounts(): array
    {
        return [
            'events' => AttendancePeriodEvent::query()->count(),
            'audits' => AuditEvent::query()->count(),
            'versions' => AttendanceDayResultVersion::query()->count(),
        ];
    }

    /**
     * @param  array{events: int, audits: int, versions: int}  $before
     */
    private function assertNothingWritten(string $periodId, array $before): void
    {
        $this->assertSame('open', AttendancePeriod::query()->findOrFail($periodId)->period_state);
        $this->assertSame($before, $this->writeCounts());
    }
}
