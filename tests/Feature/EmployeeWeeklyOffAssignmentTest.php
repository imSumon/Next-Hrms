<?php

namespace Tests\Feature;

use App\Attendance\EmployeeWeeklyOffRegistry;
use App\Leave\LeaveChargeableDays;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOffAssignment;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Tests\EmployeeDatabaseTestCase;

/**
 * GAP-P1-WO-01 (D-P1-B) on synthetic data: employee weekly-off assignments with
 * company-default fallback, bulk all-or-nothing, historical protection, audit,
 * and a published roster that never silently removes a holiday or weekly off.
 * September 2026: Fri 4, Sun 6, Tue 8, Fri 11, Sun 13, Sun 20.
 */
class EmployeeWeeklyOffAssignmentTest extends EmployeeDatabaseTestCase
{
    private const CODES = [
        'non_working_status_code' => 'O',
        'non_working_attended_status_code' => 'OW',
        'holiday_status_code' => 'H',
        'holiday_attended_status_code' => 'HW',
    ];

    public function test_employee_assignment_overrides_the_company_rule_and_falls_back_outside_its_dates(): void
    {
        $company = $this->company('Synthetic Weekly Off Precedence', 'default');
        $sunday = $this->employee($company, 'WO-SUN');
        $multi = $this->employee($company, 'WO-MULTI');
        $none = $this->employee($company, 'WO-NONE');
        $default = $this->employee($company, 'WO-DEF');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->assignWeeklyOff([$sunday], [0], '2026-09-01', '2026-09-13')->assertCreated();
        $this->assignWeeklyOff([$multi], [0, 2], '2026-09-01', null)->assertCreated();
        $this->assignWeeklyOff([$none], [], '2026-09-01', null)->assertCreated()->assertJsonPath('assignments.0.no_weekly_off', true);

        $this->assertSame(['working', 'weekly_off', 'working'], [$this->kind($sunday, '2026-09-04'), $this->kind($sunday, '2026-09-06'), $this->kind($sunday, '2026-09-08')]);
        $this->assertSame(['weekly_off', 'working'], [$this->kind($sunday, '2026-09-18'), $this->kind($sunday, '2026-09-20')], 'After effective_to the company Friday rule applies again.');
        $this->assertSame(['working', 'weekly_off', 'weekly_off'], [$this->kind($multi, '2026-09-04'), $this->kind($multi, '2026-09-06'), $this->kind($multi, '2026-09-08')]);
        $this->assertSame(['working', 'working'], [$this->kind($none, '2026-09-04'), $this->kind($none, '2026-09-06')]);
        $this->assertSame(['weekly_off', 'working'], [$this->kind($default, '2026-09-04'), $this->kind($default, '2026-09-06')]);
    }

    public function test_calendar_holidays_and_working_day_exceptions_still_win_over_the_employee_assignment(): void
    {
        $company = $this->company('Synthetic Weekly Off Calendar Wins', 'default');
        $employee = $this->employee($company, 'WO-CAL');
        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertCreated();
        $this->putJson('/api/attendance/calendar/days/2026-09-08', ['day_kind' => 'holiday', 'name' => 'Synthetic holiday'])->assertOk();
        $this->putJson('/api/attendance/calendar/days/2026-09-13', ['day_kind' => 'working_day', 'name' => 'Synthetic make-up day'])->assertOk();

        $this->assertSame(['holiday', 'working', 'weekly_off'], [$this->kind($employee, '2026-09-08'), $this->kind($employee, '2026-09-13'), $this->kind($employee, '2026-09-20')]);
    }

    public function test_a_published_roster_keeps_the_schedule_overrides_weekly_off_and_keeps_holidays(): void
    {
        $company = $this->company('Synthetic Weekly Off Roster', 'hybrid');
        $employee = $this->employee($company, 'WO-ROS');
        $late = $this->shift($company, 'Late', '11:00', '20:00');
        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertCreated();
        $this->putJson('/api/attendance/calendar/days/2026-09-08', ['day_kind' => 'holiday', 'name' => 'Synthetic holiday'])->assertOk();
        $saved = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $employee->id, 'work_date' => '2026-09-06', 'kind' => 'shift', 'shift_id' => $late->id],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-08', 'kind' => 'off'],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-09', 'kind' => 'shift', 'shift_id' => $late->id],
        ]])->assertCreated()->json('saved');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => collect($saved)->pluck('id')->all()])->assertOk();

        $sunday = $this->calculate($employee, '2026-09-06');
        $holiday = $this->calculate($employee, '2026-09-08');
        $ordinary = $this->calculate($employee, '2026-09-09');

        $this->assertSame(['working', 'weekly_off'], [$sunday['day_kind'], $sunday['overridden_calendar_day_kind']]);
        $this->assertSame(['holiday', 'holiday'], [$holiday['day_kind'], $holiday['overridden_calendar_day_kind']], 'A roster day off on a holiday stays a holiday.');
        $this->assertSame(['working', null], [$ordinary['day_kind'], $ordinary['overridden_calendar_day_kind']]);
    }

    public function test_bulk_assignment_is_all_or_nothing_and_audited(): void
    {
        $company = $this->company('Synthetic Weekly Off Bulk', 'default');
        $first = $this->employee($company, 'WO-B1');
        $second = $this->employee($company, 'WO-B2');
        $third = $this->employee($company, 'WO-B3');
        $other = Company::query()->create(['company_name' => 'Synthetic Weekly Off Other', 'status' => 'Active']);
        $foreign = Employee::query()->create(['company_id' => $other->id, 'employee_code' => 'SYN-WO-X', 'display_name' => 'Synthetic X']);
        $this->assignWeeklyOff([$third], [5], '2026-09-01', null)->assertCreated();

        $this->assignWeeklyOff([$first, $foreign], [0], '2026-09-01', null)->assertUnprocessable()->assertJsonValidationErrors(['employee_ids']);
        $this->assignWeeklyOff([$first, $second, $third], [0], '2026-10-01', null)->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertSame(1, EmployeeWeeklyOffAssignment::query()->where('company_id', $company->id)->count());

        $this->assignWeeklyOff([$first, $second], [0, 6], '2026-09-01', null)->assertCreated()->assertJsonCount(2, 'assignments')->assertJsonPath('assignments.0.weekdays', [0, 6]);
        $this->assertSame(3, EmployeeWeeklyOffAssignment::query()->where('company_id', $company->id)->count());
        $this->assertSame(3, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', EmployeeWeeklyOffRegistry::ACTION_ASSIGNED)->count());
        $this->assertSame(0, EmployeeWeeklyOffAssignment::query()->where('company_id', $other->id)->count());
    }

    public function test_finalized_periods_are_refused_and_calculated_days_need_confirmation_without_recalculation(): void
    {
        $company = $this->company('Synthetic Weekly Off Protection', 'default');
        $employee = $this->employee($company, 'WO-P');
        AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $this->assignWeeklyOff([$employee], [0], '2026-08-30', null)->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        $stored = $this->calculate($employee, '2026-09-06');
        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertStatus(409)->assertJsonPath('requires_confirmation', true)->assertJsonPath('impact.0.work_date', '2026-09-06');
        $this->assertSame(0, EmployeeWeeklyOffAssignment::query()->where('company_id', $company->id)->count());
        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null, true)->assertCreated();
        $this->assertSame(['working', 1], [$stored['day_kind'], AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->count()], 'Nothing is recalculated automatically.');
        $this->assertSame('weekly_off', $this->calculate($employee, '2026-09-06')['day_kind']);
    }

    public function test_ending_only_shortens_is_audited_and_restores_the_company_default(): void
    {
        $company = $this->company('Synthetic Weekly Off End', 'default');
        $employee = $this->employee($company, 'WO-E');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $id = $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertCreated()->json('assignments.0.id');

        $this->postJson('/api/attendance/employee-weekly-offs/'.$id.'/end', ['effective_to' => '2026-09-10', 'reason' => 'Synthetic change'])->assertOk()->assertJsonPath('assignment.effective_to', '2026-09-10');
        $this->postJson('/api/attendance/employee-weekly-offs/'.$id.'/end', ['effective_to' => '2026-09-20', 'reason' => 'Synthetic extend'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);

        $this->assertSame(['weekly_off', 'weekly_off', 'working'], [$this->kind($employee, '2026-09-06'), $this->kind($employee, '2026-09-11'), $this->kind($employee, '2026-09-13')]);
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', EmployeeWeeklyOffRegistry::ACTION_ENDED)->count());
        $this->getJson('/api/attendance/employee-weekly-offs?employee_id='.$employee->id)->assertOk()->assertJsonCount(1, 'assignments');
    }

    public function test_leave_charging_uses_the_employee_weekly_off(): void
    {
        $company = $this->company('Synthetic Weekly Off Leave', 'default');
        $employee = $this->employee($company, 'WO-L');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertCreated();

        $days = app(LeaveChargeableDays::class)->classify($company->id, $employee->id, Carbon::parse('2026-09-04'), Carbon::parse('2026-09-06'));

        $this->assertSame(['working', 'working', 'weekly_off'], array_column($days, 'day_kind'));
    }

    public function test_the_setup_grant_is_required(): void
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Weekly Off No Grant', 'status' => 'Active']);
        $this->signInFor($company, true);
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-WO-N', 'display_name' => 'Synthetic N']);

        $this->assignWeeklyOff([$employee], [0], '2026-09-01', null)->assertForbidden();
        $this->getJson('/api/attendance/employee-weekly-offs')->assertForbidden();
    }

    /**
     * @param  list<Employee>  $employees
     * @param  list<int>  $weekdays
     */
    private function assignWeeklyOff(array $employees, array $weekdays, string $from, ?string $to, bool $confirm = false): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/employee-weekly-offs', [
            'employee_ids' => array_map(fn (Employee $employee): string => $employee->id, $employees),
            'weekdays' => $weekdays,
            'effective_from' => $from,
            'effective_to' => $to,
            'reason' => 'Synthetic legacy weekly holiday',
            'confirm_impact' => $confirm,
        ]);
    }

    private function company(string $name, string $shiftWinner): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create(array_merge([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => $shiftWinner,
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ], self::CODES));
        $this->general = $this->shift($company, 'General', '09:00', '18:00');

        return $company;
    }

    private ?Shift $general = null;

    private function shift(Company $company, string $name, string $start, string $end): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function employee(Company $company, string $code): Employee
    {
        $employee = $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $this->general->id, 'candidate_kind' => 'default']);

        return $employee;
    }

    private function kind(Employee $employee, string $workDate): string
    {
        return (string) $this->calculate($employee, $workDate)['day_kind'];
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('versions'))->last();
    }
}
