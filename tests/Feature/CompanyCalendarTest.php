<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-CALENDAR-01 on synthetic data: company holidays, working-day exceptions
 * and weekly-off rules, with historical protection and impact confirmation.
 */
class CompanyCalendarTest extends EmployeeDatabaseTestCase
{
    public function test_holidays_working_day_exceptions_and_weekly_off_rules_are_managed_and_audited(): void
    {
        $setup = $this->company('Synthetic Calendar Manage');

        $holiday = $this->putJson('/api/attendance/calendar/days/2026-12-16', ['day_kind' => 'holiday', 'name' => 'Synthetic Victory Day'])->assertOk()->json('day');
        $this->putJson('/api/attendance/calendar/days/2026-12-16', ['day_kind' => 'holiday', 'name' => ' Synthetic Victory Day '])->assertOk();
        $this->putJson('/api/attendance/calendar/days/2026-12-16', ['day_kind' => 'working_day', 'name' => 'Synthetic make-up day'])
            ->assertOk()
            ->assertJsonPath('day.id', $holiday['id'])
            ->assertJsonPath('day.day_kind', 'working_day');
        $this->putJson('/api/attendance/calendar/days/2026-02-30', ['day_kind' => 'holiday', 'name' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['calendar_date']);
        $this->putJson('/api/attendance/calendar/days/2026-12-17', ['day_kind' => 'leave', 'name' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['day_kind']);
        $this->putJson('/api/attendance/calendar/days/2026-12-17', ['day_kind' => 'holiday', 'name' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->putJson('/api/attendance/calendar/days/2026-12-17', ['day_kind' => 'holiday', 'name' => 'Synthetic', 'company_id' => $setup->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);

        $friday = $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated()->json('rule');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-06-01', 'effective_to' => '2026-06-30'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 7, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['weekday']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$friday['id'].'/end', ['effective_to' => '2026-12-31'])->assertOk()->assertJsonPath('rule.effective_to', '2026-12-31');
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$friday['id'].'/end', ['effective_to' => '2027-01-31'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$friday['id'].'/end', ['effective_to' => '2025-12-31'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $saturday = $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 6, 'effective_from' => '2027-01-01', 'effective_to' => ''])->assertCreated()->json('rule');
        $this->assertNull($saturday['effective_to']);

        $snapshot = $this->getJson('/api/attendance/calendar?year=2026')->assertOk();
        $this->assertSame([['2026-12-16', 'working_day', 'Synthetic make-up day']], collect($snapshot->json('days'))->map(fn (array $day): array => [$day['calendar_date'], $day['day_kind'], $day['name']])->all());
        $this->assertCount(2, $snapshot->json('weekly_off_rules'));
        $this->assertSame([], $this->getJson('/api/attendance/calendar?year=2027')->assertOk()->json('days'));
        $this->getJson('/api/attendance/calendar?year=1999')->assertUnprocessable()->assertJsonValidationErrors(['year']);

        $this->postJson('/api/attendance/calendar/days/'.$holiday['id'].'/remove')->assertOk();
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$saturday['id'].'/remove')->assertOk();
        $this->assertSame(0, AttendanceCalendarDay::query()->where('company_id', $setup->id)->count());
        $this->assertSame(1, AttendanceWeeklyOffRule::query()->where('company_id', $setup->id)->count());

        $actions = AuditEvent::query()->where('company_id', $setup->id)->pluck('action_kind')->countBy()->all();
        $this->assertSame(2, $actions[AuditEvent::ACTION_CALENDAR_DAY_SAVED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_CALENDAR_DAY_REMOVED] ?? 0);
        $this->assertSame(2, $actions[AuditEvent::ACTION_WEEKLY_OFF_RULE_ADDED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_WEEKLY_OFF_RULE_ENDED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_WEEKLY_OFF_RULE_REMOVED] ?? 0);
    }

    public function test_the_calendar_needs_the_setup_grant_and_stays_inside_the_company(): void
    {
        $this->company('Synthetic Calendar Own');
        $dayId = $this->putJson('/api/attendance/calendar/days/2026-12-16', ['day_kind' => 'holiday', 'name' => 'Synthetic'])->assertOk()->json('day.id');
        $ruleId = $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated()->json('rule.id');

        $this->company('Synthetic Calendar Other');
        $this->assertSame([], $this->getJson('/api/attendance/calendar?year=2026')->assertOk()->json('days'));
        $this->postJson('/api/attendance/calendar/days/'.$dayId.'/remove')->assertUnprocessable()->assertJsonValidationErrors(['calendar_day']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$ruleId.'/end', ['effective_to' => '2026-06-30'])->assertUnprocessable()->assertJsonValidationErrors(['rule']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$ruleId.'/remove')->assertUnprocessable()->assertJsonValidationErrors(['rule']);

        $ungranted = Company::query()->create(['company_name' => 'Synthetic Calendar Ungranted', 'status' => 'Active']);
        $this->signInFor($ungranted, false);
        $this->getJson('/api/attendance/calendar?year=2026')->assertForbidden();
        $this->putJson('/api/attendance/calendar/days/2026-12-17', ['day_kind' => 'holiday', 'name' => 'Synthetic'])->assertForbidden();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 6, 'effective_from' => '2026-01-01'])->assertForbidden();
        $this->assertTrue(AttendanceCalendarDay::query()->whereKey($dayId)->exists());
        $this->assertNull(AttendanceWeeklyOffRule::query()->find($ruleId)->effective_to);
    }

    public function test_finalized_periods_refuse_creating_changing_and_removing_calendar_entries(): void
    {
        $setup = $this->company('Synthetic Calendar Finalized');
        AttendancePeriod::query()->create(['company_id' => $setup->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $seeded = AttendanceCalendarDay::query()->create(['company_id' => $setup->id, 'calendar_date' => '2026-08-11', 'day_kind' => 'holiday', 'name' => 'Synthetic seeded holiday']);
        $rule = AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 2, 'effective_from' => '2026-07-01']);

        $this->putJson('/api/attendance/calendar/days/2026-08-10', ['day_kind' => 'holiday', 'name' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['calendar_date']);
        $this->putJson('/api/attendance/calendar/days/2026-08-11', ['day_kind' => 'working_day', 'name' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['calendar_date']);
        $this->postJson('/api/attendance/calendar/days/'.$seeded->id.'/remove')->assertUnprocessable()->assertJsonValidationErrors(['calendar_date']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 1, 'effective_from' => '2026-08-01'])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$rule->id.'/end', ['effective_to' => '2026-08-15'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$rule->id.'/remove')->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        $this->assertSame('holiday', $seeded->fresh()->day_kind);
        $this->assertNull($rule->fresh()->effective_to);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$rule->id.'/end', ['effective_to' => '2026-09-30'])->assertOk();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 1, 'effective_from' => '2026-09-01'])->assertCreated();
        $this->putJson('/api/attendance/calendar/days/2026-09-10', ['day_kind' => 'holiday', 'name' => 'Synthetic'])->assertOk();
    }

    public function test_changes_over_calculated_days_need_confirmation_and_do_not_recalculate(): void
    {
        $setup = $this->company('Synthetic Calendar Impact');
        $employee = $this->employedSince(Employee::query()->create(['company_id' => $setup->id, 'employee_code' => 'SYN-CI-1', 'display_name' => 'Synthetic CI-1']));
        $shift = Shift::query()->create(['company_id' => $setup->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $setup->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
        app(PunchRecordingRegistry::class)->record($setup->id, ['employee_id' => $employee->id, 'identity_value' => $employee->employee_code, 'source_name' => 'synthetic calendar test', 'event_at' => '2026-09-02T09:00:00+06:00']);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated();

        $this->putJson('/api/attendance/calendar/days/2026-09-02', ['day_kind' => 'holiday', 'name' => 'Synthetic'])
            ->assertStatus(409)
            ->assertJsonPath('requires_confirmation', true)
            ->assertJsonPath('impact.0.work_date', '2026-09-02');
        $this->assertSame(0, AttendanceCalendarDay::query()->where('company_id', $setup->id)->count());
        $dayId = $this->putJson('/api/attendance/calendar/days/2026-09-02', ['day_kind' => 'holiday', 'name' => 'Synthetic', 'confirm_impact' => true])
            ->assertOk()
            ->assertJsonPath('impact.0.employee_id', $employee->id)
            ->json('day.id');
        $this->putJson('/api/attendance/calendar/days/2026-09-02', ['day_kind' => 'holiday', 'name' => 'Synthetic renamed'])->assertOk()->assertJsonPath('impact', []);
        $this->postJson('/api/attendance/calendar/days/'.$dayId.'/remove')->assertStatus(409);
        $this->postJson('/api/attendance/calendar/days/'.$dayId.'/remove', ['confirm_impact' => true])->assertOk();

        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 3, 'effective_from' => '2026-09-01'])->assertStatus(409)->assertJsonPath('impact.0.work_date', '2026-09-02');
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 4, 'effective_from' => '2026-09-01'])->assertCreated()->assertJsonPath('impact', []);
        $wednesday = $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 3, 'effective_from' => '2026-09-01', 'confirm_impact' => true])->assertCreated()->json('rule.id');
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$wednesday.'/end', ['effective_to' => '2026-09-01'])->assertStatus(409);
        $this->postJson('/api/attendance/calendar/weekly-off-rules/'.$wednesday.'/remove')->assertStatus(409);

        $versions = AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->get();
        $this->assertCount(1, $versions);
        $this->assertSame('working', $versions->sole()->day_kind);
    }

    public function test_the_database_refuses_overlapping_weekly_off_rules(): void
    {
        $setup = $this->company('Synthetic Calendar Overlap');
        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);

        try {
            DB::transaction(fn () => AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-06-01']));
            $this->fail('An overlapping weekly-off rule was stored.');
        } catch (QueryException $exception) {
            $this->assertSame('23P01', $exception->errorInfo[0]);
        }

        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 5, 'effective_from' => '2026-07-01']);
        AttendanceWeeklyOffRule::query()->create(['company_id' => $setup->id, 'weekday' => 6, 'effective_from' => '2026-03-01']);
        $this->assertSame(3, AttendanceWeeklyOffRule::query()->where('company_id', $setup->id)->count());
    }

    private function company(string $name): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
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

        return $company;
    }
}
