<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarDay;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\RosterSourceDay;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Support\Carbon;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-CALENDAR-01 on synthetic data: how the company calendar drives day
 * processing, roster precedence and the period report.
 */
class CalendarAttendanceIntegrationTest extends EmployeeDatabaseTestCase
{
    private const CODES = [
        'non_working_status_code' => 'O',
        'non_working_attended_status_code' => 'OW',
        'holiday_status_code' => 'H',
        'holiday_attended_status_code' => 'HW',
    ];

    public function test_holidays_and_weekly_offs_use_their_status_codes_and_keep_punch_traceability(): void
    {
        $setup = $this->company('Synthetic Calendar Codes', 'default', self::CODES);
        $employee = $this->employee($setup, 'CC-1');
        $this->assign($setup, $employee, $this->shift($setup, 'General', '09:00', '18:00'));
        $this->holiday('2026-09-02');
        $this->holiday('2026-09-11');
        $this->putJson('/api/attendance/calendar/days/2026-09-18', ['day_kind' => 'working_day', 'name' => 'Synthetic make-up day'])->assertOk();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->punch($setup, $employee, '2026-09-02T09:30:00+06:00');
        $this->punch($setup, $employee, '2026-09-02T18:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-18T09:10:00+06:00');
        $this->punch($setup, $employee, '2026-09-18T18:00:00+06:00');

        $attendedHoliday = $this->calculate($employee, '2026-09-02');
        $weeklyOff = $this->calculate($employee, '2026-09-04');
        $holidayOnWeeklyOff = $this->calculate($employee, '2026-09-11');
        $exception = $this->calculate($employee, '2026-09-18');

        $this->assertSame(['HW', 'holiday', false, null, null], [$attendedHoliday['status_code'], $attendedHoliday['day_kind'], $attendedHoliday['incomplete'], $attendedHoliday['late_seconds'], $attendedHoliday['early_seconds']]);
        $this->assertNotNull($attendedHoliday['selected_in_event_id']);
        $this->assertNotNull($attendedHoliday['selected_out_event_id']);
        $this->assertSame(['O', 'weekly_off', false], [$weeklyOff['status_code'], $weeklyOff['day_kind'], $weeklyOff['incomplete']]);
        $this->assertSame(['H', 'holiday'], [$holidayOnWeeklyOff['status_code'], $holidayOnWeeklyOff['day_kind']]);
        $this->assertSame(['P', 'working', 600], [$exception['status_code'], $exception['day_kind'], $exception['late_seconds']]);

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['holiday_status_code' => null, 'holiday_attended_status_code' => null]);
        $this->holiday('2026-09-24');
        $fallback = $this->calculate($employee, '2026-09-24');
        $this->assertSame(['O', 'holiday'], [$fallback['status_code'], $fallback['day_kind']]);

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['non_working_status_code' => null, 'non_working_attended_status_code' => null]);
        $this->holiday('2026-09-23');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-23'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_day_code']);
    }

    public function test_published_rosters_win_over_the_calendar_and_drafts_are_ignored(): void
    {
        $setup = $this->company('Synthetic Calendar Roster', 'hybrid', self::CODES);
        $employee = $this->employee($setup, 'CR-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00');
        $late = $this->shift($setup, 'Late', '11:00', '20:00');
        $this->assign($setup, $employee, $general);
        $this->holiday('2026-09-02');
        $this->holiday('2026-09-09');
        $this->putJson('/api/attendance/calendar/days/2026-09-18', ['day_kind' => 'working_day', 'name' => 'Synthetic make-up day'])->assertOk();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $published = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'kind' => 'shift', 'shift_id' => $late->id],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-18', 'kind' => 'off'],
        ]])->assertCreated()->json('saved');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => collect($published)->pluck('id')->all()])->assertOk()->assertJsonCount(2, 'published');
        $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => '2026-09-09', 'kind' => 'shift', 'shift_id' => $late->id]]])->assertCreated();
        $this->punch($setup, $employee, '2026-09-02T11:00:00+06:00');
        $this->punch($setup, $employee, '2026-09-02T20:00:00+06:00');

        $rosteredHoliday = $this->calculate($employee, '2026-09-02');
        $rosterOffOnException = $this->calculate($employee, '2026-09-18');
        $draftOnHoliday = $this->calculate($employee, '2026-09-09');

        // D-P1-B: the roster sets the schedule (Late shift window) but the holiday entitlement is kept.
        $this->assertSame(['HW', 'holiday', 'holiday', $this->versionOf($late)], [$rosteredHoliday['status_code'], $rosteredHoliday['day_kind'], $rosteredHoliday['overridden_calendar_day_kind'], $rosteredHoliday['shift_version_id']]);
        $this->assertNotNull($rosteredHoliday['selected_in_event_id'], 'Punches in the rostered window are the holiday-work evidence.');
        $this->assertSame(['O', 'roster_off'], [$rosterOffOnException['status_code'], $rosterOffOnException['day_kind']]);
        $this->assertSame(['H', 'holiday', $this->versionOf($general)], [$draftOnHoliday['status_code'], $draftOnHoliday['day_kind'], $draftOnHoliday['shift_version_id']]);
    }

    public function test_strict_roster_mode_accepts_calendar_non_working_days(): void
    {
        $setup = $this->company('Synthetic Calendar Strict', 'roster', self::CODES);
        $employee = $this->employee($setup, 'CS-1');
        $this->assign($setup, $employee, $this->shift($setup, 'General', '09:00', '18:00'));
        $unassigned = $this->employee($setup, 'CS-2');
        $this->holiday('2026-09-02');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();

        $holiday = $this->calculate($employee, '2026-09-02');
        $this->assertSame(['H', 'holiday'], [$holiday['status_code'], $holiday['day_kind']]);
        $this->assertSame('weekly_off', $this->calculate($employee, '2026-09-04')['day_kind']);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-03'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.shift_winner.0', 'No published roster entry exists for this employee and date.');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $unassigned->id, 'work_date' => '2026-09-02'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.shift_winner.0', 'This company holiday has no assigned shift to reference for this employee. Assign a shift for this date.');
    }

    public function test_the_period_report_expects_and_classifies_calendar_days_and_flags_attended_non_working_days(): void
    {
        $setup = $this->company('Synthetic Calendar Report', 'default', self::CODES);
        $employee = $this->employee($setup, 'CP-1');
        $this->assign($setup, $employee, $this->shift($setup, 'General', '09:00', '18:00'));
        $this->holiday('2026-09-02');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 6, 'effective_from' => '2026-01-01'])->assertCreated();
        foreach (['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-05'] as $date) {
            $this->punch($setup, $employee, $date.'T09:00:00+06:00');
            $this->punch($setup, $employee, $date.'T18:00:00+06:00');
        }

        $partial = $this->getJson('/api/attendance/report?from=2026-09-01&to=2026-09-07')->assertOk();
        $this->assertSame(7, $partial->json('totals.expected'));
        $this->assertCount(7, $partial->json('missing_results'));
        foreach (range(1, 7) as $day) {
            $this->calculate($employee, sprintf('2026-09-%02d', $day));
        }

        $report = $this->getJson('/api/attendance/report?from=2026-09-01&to=2026-09-07')->assertOk();
        $this->assertSame(['expected' => 7, 'processed' => 7, 'present' => 2, 'incomplete' => 2, 'non_working' => 3], array_intersect_key($report->json('totals'), array_flip(['expected', 'processed', 'present', 'incomplete', 'non_working'])));
        $this->assertTrue($report->json('reconciled'));
        $this->assertSame([], $report->json('missing_results'));
        $this->assertSame([], $report->json('unprocessed_punches'));
        $this->assertSame([['2026-09-02', 'holiday', 'HW'], ['2026-09-05', 'weekly_off', 'OW']], collect($report->json('non_working_attendance_review'))->map(fn (array $row): array => [$row['work_date'], $row['day_kind'], $row['status_code']])->all());
    }

    public function test_the_legacy_roster_window_mode_ignores_the_calendar(): void
    {
        $setup = $this->company('Synthetic Calendar VTL', 'roster', [
            'punch_selection' => 'margin_first_and_last',
            'working_day_code' => 'W',
            'non_working_day_code' => 'H',
            'non_working_status_code' => 'H',
            'non_working_attended_status_code' => 'HP',
        ]);
        $employee = $this->employee($setup, 'CV-1');
        $shift = $this->shift($setup, 'Synthetic window day', '09:00:59', '17:30:00');
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'roster', 'roster_work_date' => '2026-09-04', 'source_system' => 'synthetic_attendance_test']);
        RosterSourceDay::query()->create([
            'company_id' => $setup->id,
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'work_date' => '2026-09-04',
            'source_day_code' => 'W',
            'always_present' => false,
            'source_roster_flag' => 'No',
            'window_starts_at' => Carbon::parse('2026-09-04T07:30:00+06:00')->utc(),
            'window_ends_at' => Carbon::parse('2026-09-05T05:55:00+06:00')->utc(),
            'shift_starts_at' => Carbon::parse('2026-09-04T09:00:59+06:00')->utc(),
            'shift_ends_at' => Carbon::parse('2026-09-04T17:30:00+06:00')->utc(),
            'absent_after_at' => Carbon::parse('2026-09-04T10:00:00+06:00')->utc(),
            'source_system' => 'synthetic_attendance_test',
            'source_key' => $employee->employee_code.':2026-09-04',
            'source_catalog_key' => 'synthetic',
            'source_employee_key' => $employee->employee_code,
            'source_shift_key' => 'synthetic',
        ]);
        AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-09-04', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-01-01']);
        $this->punch($setup, $employee, '2026-09-04T08:50:00+06:00');
        $this->punch($setup, $employee, '2026-09-04T17:45:00+06:00');

        $result = $this->calculate($employee, '2026-09-04');

        $this->assertSame(['P', null, 0], [$result['status_code'], $result['day_kind'], $result['late_seconds']]);
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function company(string $name, string $shiftWinner, array $policy = []): Company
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
        ], $policy));

        return $company;
    }

    private function shift(Company $company, string $name, string $start, string $end): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function assign(Company $company, Employee $employee, Shift $shift): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
    }

    private function versionOf(Shift $shift): string
    {
        return ShiftVersion::query()->where('shift_id', $shift->id)->value('id');
    }

    private function holiday(string $date): void
    {
        $this->putJson('/api/attendance/calendar/days/'.$date, ['day_kind' => 'holiday', 'name' => 'Synthetic holiday'])->assertOk();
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
            'source_name' => 'synthetic calendar test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate, int $status = 201): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertStatus($status)->json('versions'))->last();
    }
}
