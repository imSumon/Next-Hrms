<?php

namespace Tests\Feature;

use App\Attendance\AttendancePeriodReport;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Tests\EmployeeDatabaseTestCase;

/**
 * Period-report expectations follow the same schedule resolution as the
 * attendance processor: drafts never count, dated assignments count only
 * inside their range, and hybrid combines both sources.
 */
class AttendanceExpectedDaysTest extends EmployeeDatabaseTestCase
{
    public function test_roster_mode_expects_published_and_legacy_entries_but_never_drafts(): void
    {
        [$company, $shift] = $this->company('Synthetic Expected Roster', 'roster');
        $employee = $this->employee($company, 'EX-R1');
        $this->roster($company, $employee, $shift, '2026-09-01', null);
        $this->roster($company, $employee, $shift, '2026-09-02', 'published');
        $this->roster($company, $employee, $shift, '2026-09-03', 'draft');
        $this->default($company, $employee, $shift, null, null);

        $expected = $this->expected($company, '2026-09-01', '2026-09-05');

        $this->assertSame(['2026-09-01', '2026-09-02'], $expected);
    }

    public function test_default_mode_respects_dated_ranges_and_the_undated_fallback(): void
    {
        [$company, $shift] = $this->company('Synthetic Expected Default', 'default');
        $dated = $this->employee($company, 'EX-D1');
        $undated = $this->employee($company, 'EX-D2');
        $this->default($company, $dated, $shift, '2026-09-03', '2026-09-04');
        $this->default($company, $dated, $shift, '2026-09-10', null);
        $this->default($company, $undated, $shift, null, null);
        $this->roster($company, $dated, $shift, '2026-09-01', 'published');

        $report = app(AttendancePeriodReport::class)->build($company->id, '2026-09-01', '2026-09-05');
        $byEmployee = collect($report['missing_results'])->groupBy('employee_id')->map(fn ($rows) => $rows->pluck('work_date')->all());

        $this->assertSame(['2026-09-03', '2026-09-04'], $byEmployee[$dated->id]);
        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05'], $byEmployee[$undated->id]);
        $this->assertSame(7, $report['totals']['expected']);
    }

    public function test_hybrid_mode_combines_published_roster_and_assignments_without_double_counting(): void
    {
        [$company, $shift] = $this->company('Synthetic Expected Hybrid', 'hybrid');
        $employee = $this->employee($company, 'EX-H1');
        $this->default($company, $employee, $shift, '2026-09-02', '2026-09-03');
        $this->roster($company, $employee, $shift, '2026-09-03', 'published');
        $this->roster($company, $employee, $shift, '2026-09-05', 'published');
        $this->roster($company, $employee, $shift, '2026-09-04', 'draft');

        $this->assertSame(['2026-09-02', '2026-09-03', '2026-09-05'], $this->expected($company, '2026-09-01', '2026-09-06'));
    }

    public function test_strict_roster_mode_expects_calendar_non_working_days_once_for_assigned_employees(): void
    {
        [$company, $shift] = $this->company('Synthetic Expected Strict Calendar', 'roster');
        $this->version($company, $shift);
        $this->calendar($company);
        $assigned = $this->employee($company, 'EX-S1');
        $rosteredOnHoliday = $this->employee($company, 'EX-S2');
        $unassigned = $this->employee($company, 'EX-S3');
        foreach ([$assigned, $rosteredOnHoliday] as $employee) {
            $this->default($company, $employee, $shift, null, null);
            $this->roster($company, $employee, $shift, '2026-09-01', 'published');
        }
        $this->roster($company, $assigned, $shift, '2026-09-02', 'draft');
        $this->roster($company, $rosteredOnHoliday, $shift, '2026-09-02', 'published');
        $this->roster($company, $unassigned, $shift, '2026-09-03', 'published');

        $report = app(AttendancePeriodReport::class)->build($company->id, '2026-09-01', '2026-09-06');
        $byEmployee = collect($report['missing_results'])->groupBy('employee_id')->map(fn ($rows) => $rows->pluck('work_date')->sort()->values()->all());

        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-04'], $byEmployee[$assigned->id]);
        $this->assertSame(['2026-09-01', '2026-09-02', '2026-09-04'], $byEmployee[$rosteredOnHoliday->id]);
        $this->assertSame(['2026-09-03'], $byEmployee[$unassigned->id]);
        $this->assertSame(7, $report['totals']['expected']);
        $this->assertSame(7, collect($report['missing_results'])->unique(fn (array $row): string => $row['employee_id'].$row['work_date'])->count());

        AttendancePolicy::query()->where('company_id', $company->id)->update(['punch_selection' => 'margin_first_and_last']);
        $this->assertSame(['2026-09-01', '2026-09-01', '2026-09-02', '2026-09-03'], $this->expected($company, '2026-09-01', '2026-09-06'));
    }

    public function test_strict_roster_finalization_waits_for_calendar_days_and_then_succeeds(): void
    {
        [$company, $shift] = $this->company('Synthetic Expected Strict Finalize', 'roster');
        $user = auth()->user();
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::FINALIZE_PERIOD, 'authorized_at' => now()]);
        AttendancePolicy::query()->where('company_id', $company->id)->update(['non_working_status_code' => 'O', 'holiday_status_code' => 'H']);
        $this->version($company, $shift);
        $this->calendar($company);
        $employee = $this->employee($company, 'EX-F1');
        $this->default($company, $employee, $shift, null, null);
        $this->roster($company, $employee, $shift, '2026-09-01', 'published');
        $this->roster($company, $employee, $shift, '2026-09-03', 'published');
        foreach (['2026-09-01', '2026-09-03'] as $date) {
            $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $date])->assertCreated();
        }
        $periodId = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-04'])->assertCreated()->json('period.id');

        $blocked = $this->postJson('/api/attendance/periods/'.$periodId.'/finalize')->assertUnprocessable();
        $this->assertContains('2 expected employee-days have no result.', $blocked->json('errors.period_state'));

        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated()->assertJsonPath('versions.0.status_code', 'H');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-04'])->assertCreated()->assertJsonPath('versions.0.day_kind', 'weekly_off');
        $this->postJson('/api/attendance/periods/'.$periodId.'/finalize')->assertOk()->assertJsonPath('period.period_state', 'finalized');
    }

    /**
     * Holiday on Wednesday 2026-09-02, weekly offs on Friday and Saturday,
     * and a working-day exception on Saturday 2026-09-05.
     */
    private function calendar(Company $company): void
    {
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-09-05', 'day_kind' => 'working_day', 'name' => 'Synthetic make-up day']);
        foreach ([5, 6] as $weekday) {
            AttendanceWeeklyOffRule::query()->create(['company_id' => $company->id, 'weekday' => $weekday, 'effective_from' => '2026-01-01']);
        }
    }

    private function version(Company $company, Shift $shift): void
    {
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
    }

    /**
     * @return list<string>
     */
    private function expected(Company $company, string $from, string $to): array
    {
        $report = app(AttendancePeriodReport::class)->build($company->id, $from, $to);
        $this->assertSame(count($report['missing_results']), $report['totals']['expected']);

        return collect($report['missing_results'])->pluck('work_date')->sort()->values()->all();
    }

    /**
     * @return array{0: Company, 1: Shift}
     */
    private function company(string $name, string $shiftWinner): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $this->signInFor($company, false);
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => $shiftWinner,
            'punch_selection' => 'first_and_last',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);

        return [$company, Shift::query()->create(['company_id' => $company->id, 'name' => 'General'])];
    }

    private function roster(Company $company, Employee $employee, Shift $shift, string $date, ?string $state): void
    {
        ShiftAssignmentCandidate::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'candidate_kind' => 'roster',
            'roster_work_date' => $date,
            'roster_entry_kind' => $state === null ? null : 'shift',
            'roster_state' => $state,
            'published_by_user_id' => $state === 'published' ? auth()->id() : null,
            'published_at' => $state === 'published' ? now() : null,
        ]);
    }

    private function default(Company $company, Employee $employee, Shift $shift, ?string $from, ?string $to): void
    {
        ShiftAssignmentCandidate::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'candidate_kind' => 'default',
            'effective_from' => $from,
            'effective_to' => $to,
        ]);
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }
}
