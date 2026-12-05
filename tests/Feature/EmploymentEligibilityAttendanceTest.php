<?php

namespace Tests\Feature;

use App\Employees\EmploymentEligibility;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmploymentEpisode;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-FIX-01B (H8) on synthetic data, September 2026 (30 days): attendance follows
 * employment episodes (joining and last working dates included), never deletes or
 * rewrites results, and blocks closing and handoff on results outside employment.
 */
class EmploymentEligibilityAttendanceTest extends EmployeeDatabaseTestCase
{
    public function test_expected_days_follow_joining_separation_rehire_and_historical_inactive_episodes(): void
    {
        $f = $this->fixture('Synthetic Eligibility Days');

        $days = collect($this->postJson('/api/attendance/batches/preview', ['from' => '2026-09-01', 'to' => '2026-09-30'])->assertOk()->json('days'))
            ->countBy('employee_code')->all();
        ksort($days);
        // full month 30, joins 15th 16, separated 10th 10, rehire 1–5 and 21–30 15, inactive to 20th 20;
        // no recorded employment (SYN-NOEP): undetermined, so none of its days is expected or counted absent.
        $this->assertSame(['SYN-FULL' => 30, 'SYN-INACTIVE' => 20, 'SYN-JOIN' => 16, 'SYN-REHIRE' => 15, 'SYN-SEP' => 10], $days);
        $this->calculate($f['NOEP'], '2026-09-15', 422)->assertJsonPath('errors.employee_id.0', EmploymentEligibility::UNDETERMINED);
        $this->assertSame(0, AttendanceDayResult::query()->where('employee_id', $f['NOEP']->id)->count());

        $this->calculate($f['JOIN'], '2026-09-14', 422)->assertJsonPath('errors.work_date.0', EmploymentEligibility::NOT_EMPLOYED);
        $this->calculate($f['JOIN'], '2026-09-15', 201);
        $this->calculate($f['SEP'], '2026-09-10', 201);
        $this->calculate($f['SEP'], '2026-09-11', 422);
        $this->calculate($f['REHIRE'], '2026-09-05', 201);
        $this->calculate($f['REHIRE'], '2026-09-12', 422);
        $this->calculate($f['REHIRE'], '2026-09-21', 201);
        $this->calculate($f['INACTIVE'], '2026-09-20', 201);
        $this->calculate($f['INACTIVE'], '2026-09-21', 422);
        $this->assertSame(0, AttendanceDayResult::query()->where('employee_id', $f['JOIN']->id)->whereDate('work_date', '<', '2026-09-15')->count());
    }

    public function test_unscheduled_employees_block_closing_until_assigned_and_handoff_counts_only_eligible_days(): void
    {
        $f = $this->fixture('Synthetic Eligibility Closing');
        $this->batch('2026-09-01', '2026-09-30');
        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-30'])->assertCreated()->json('period.id');

        $report = $this->getJson('/api/attendance/periods/'.$period)->assertOk();
        $report->assertJsonPath('report.unscheduled_employees.0.employee_code', 'SYN-UNSCHED')
            ->assertJsonPath('report.unscheduled_employees.0.eligible_days', 30)
            ->assertJsonPath('report.employees_without_employment_record.0.employee_code', 'SYN-NOEP')
            ->assertJsonPath('report.ineligible_results', [])
            ->assertJsonPath('report.totals.expected', 91);
        $refused = implode(' ', $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()->json('errors.period_state'));
        $this->assertStringContainsString('1 employees were employed in this period but have no shift assignment', $refused);
        $this->assertStringContainsString('1 employees have a shift or attendance results but no recorded employment period', $refused);

        $this->assign($f['company'], $f['UNSCHED'], $f['shift']);
        $this->employedSince($f['NOEP'], '2020-01-01');
        $this->batch('2026-09-01', '2026-09-30');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()
            ->assertJsonPath('employee_count', 7)
            ->assertJsonPath('line_count', 151);
    }

    public function test_existing_results_outside_employment_block_closing_and_handoff_without_being_changed(): void
    {
        $f = $this->fixture('Synthetic Eligibility Existing');
        $this->assign($f['company'], $f['UNSCHED'], $f['shift']);
        $this->employedSince($f['NOEP'], '2020-01-01');
        $this->batch('2026-09-01', '2026-09-30');
        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-30'])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();

        // A separation recorded after closing: 20 finalized days now fall after the last working date.
        EmploymentEpisode::query()->where('employee_id', $f['FULL']->id)->update(['episode_status' => 'separated', 'last_working_date' => '2026-09-10']);
        $before = AttendanceDayResultVersion::query()->where('employee_id', $f['FULL']->id)->count();
        $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertUnprocessable()
            ->assertJsonPath('errors.period_state.0', '20 employee-days in this period have attendance results outside the employment dates of the employee, or for an employee with no recorded employment period. Payroll handoff is refused until they are resolved.');

        $this->postJson('/api/attendance/periods/'.$period.'/reopen', ['reason' => 'Synthetic separation correction'])->assertOk();
        $this->getJson('/api/attendance/periods/'.$period)->assertOk()->assertJsonCount(20, 'report.ineligible_results')
            ->assertJsonPath('report.ineligible_results.0.employee_code', 'SYN-FULL')
            ->assertJsonPath('report.ineligible_results.0.work_date', '2026-09-11');
        $refused = implode(' ', $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertUnprocessable()->json('errors.period_state'));
        $this->assertStringContainsString('20 employee-days have attendance results outside the employment dates', $refused);
        $this->assertStringNotContainsString('can no longer be evaluated', $refused);

        // Recalculating such a day is refused; nothing is deleted or rewritten.
        $this->calculate($f['FULL'], '2026-09-15', 422)->assertJsonPath('errors.work_date.0', EmploymentEligibility::NOT_EMPLOYED);
        $this->assertSame($before, AttendanceDayResultVersion::query()->where('employee_id', $f['FULL']->id)->count());
        $this->assertSame(30, AttendanceDayResult::query()->where('employee_id', $f['FULL']->id)->count());
    }

    public function test_eligibility_uses_only_the_active_companys_episodes(): void
    {
        $north = $this->fixture('Synthetic Eligibility North');
        $south = Company::query()->create(['company_name' => 'Synthetic Eligibility South', 'status' => 'Active']);
        $southEmployee = Employee::query()->create(['company_id' => $south->id, 'employee_code' => 'SYN-SOUTH', 'display_name' => 'Synthetic South']);
        $this->episode($south, $southEmployee, '2020-01-01', null, 'Open');

        $eligibility = app(EmploymentEligibility::class);
        $this->assertNull($eligibility->eligibleOn($north['company']->id, $southEmployee->id, '2026-09-15'));
        $this->assertTrue($eligibility->eligibleOn($south->id, $southEmployee->id, '2026-09-15'));
        $this->assertArrayNotHasKey($southEmployee->id, $eligibility->ranges($north['company']->id));
        $this->postJson('/api/attendance/day-results', ['employee_id' => $southEmployee->id, 'work_date' => '2026-09-15'])
            ->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::REOPEN_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last',
            'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'present_status_code' => 'P', 'incomplete_status_code' => 'A',
            'non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW', 'correction_fields' => '',
        ]);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        $episodes = [
            'FULL' => [['2020-01-01', null, 'Open']],
            'JOIN' => [['2026-09-15', null, 'Open']],
            'SEP' => [['2020-01-01', '2026-09-10', 'separated']],
            'REHIRE' => [['2020-01-01', '2026-09-05', 'separated'], ['2026-09-21', null, 'Open']],
            'INACTIVE' => [['2020-01-01', '2026-09-20', 'inactive']],
            'UNSCHED' => [['2020-01-01', null, 'Open']],
            'NOEP' => [],
        ];
        $f = ['company' => $company, 'shift' => $shift];
        foreach ($episodes as $code => $rows) {
            $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]);
            foreach ($rows as [$joining, $leaving, $status]) {
                $this->episode($company, $employee, $joining, $leaving, $status);
            }
            if ($code !== 'UNSCHED') {
                $this->assign($company, $employee, $shift);
            }
            $f[$code] = $employee;
        }

        return $f;
    }

    private function episode(Company $company, Employee $employee, string $joining, ?string $leaving, string $status): void
    {
        EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $joining, 'last_working_date' => $leaving, 'episode_status' => $status]);
    }

    private function assign(Company $company, Employee $employee, Shift $shift): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
    }

    private function calculate(Employee $employee, string $workDate, int $status): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertStatus($status);
    }

    private function batch(string $from, string $to): void
    {
        $preview = $this->postJson('/api/attendance/batches/preview', ['from' => $from, 'to' => $to])->assertOk();
        $this->postJson('/api/attendance/batches', ['from' => $from, 'to' => $to, 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic eligibility batch'])->assertOk();
    }
}
