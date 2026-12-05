<?php

namespace Tests\Feature;

use App\Models\AttendanceDayResult;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-FIX-01A (B1) on synthetic data: the weekly-off status codes are configured through
 * the supported policy save, and weekly offs then calculate, batch, close and hand off.
 */
class WeeklyOffStatusConfigurationTest extends EmployeeDatabaseTestCase
{
    public function test_weekly_off_codes_are_saved_audited_and_kept_when_omitted(): void
    {
        $company = $this->company('Synthetic Weekly Off Save');

        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => ' O ', 'non_working_attended_status_code' => 'OW'])
            ->assertOk()
            ->assertJsonPath('policy.non_working_status_code', 'O')
            ->assertJsonPath('policy.non_working_attended_status_code', 'OW');
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->sole();
        $this->assertSame(['non_working_status_code' => null, 'non_working_attended_status_code' => null], $audit->previous_value);
        $this->assertSame(['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW'], $audit->new_value);

        // Omitted: both codes are kept and no weekly-off change is audited.
        $this->putJson('/api/attendance/setup/policy', array_merge($this->policy(), ['grace_seconds' => 120]))->assertOk()
            ->assertJsonPath('policy.non_working_status_code', 'O')
            ->assertJsonPath('policy.non_working_attended_status_code', 'OW');
        $updates = AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->get()->pluck('new_value')->all();
        $this->assertEqualsCanonicalizing([['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW'], ['grace_seconds' => 120]], $updates);

        // Sent empty: the worked code is cleared; the weekly-off code alone is valid.
        $this->putJson('/api/attendance/setup/policy', array_merge($this->policy(), ['grace_seconds' => 120, 'non_working_attended_status_code' => '']))->assertOk()
            ->assertJsonPath('policy.non_working_status_code', 'O')
            ->assertJsonPath('policy.non_working_attended_status_code', null);
    }

    public function test_the_worked_code_needs_the_weekly_off_code_and_bad_values_are_refused(): void
    {
        $company = $this->company('Synthetic Weekly Off Validation');

        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_attended_status_code' => 'OW'])
            ->assertUnprocessable()->assertJsonValidationErrors(['non_working_status_code']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => '', 'non_working_attended_status_code' => 'OW'])
            ->assertUnprocessable()->assertJsonValidationErrors(['non_working_status_code']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => str_repeat('O', 41)])
            ->assertUnprocessable()->assertJsonValidationErrors(['non_working_status_code']);

        // Clearing the weekly-off code while a worked code is stored is refused against the stored value.
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW'])->assertOk();
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.non_working_status_code.0', 'Set the weekly-off status code before the weekly-off-worked status code.');
        $this->assertSame(['O', 'OW'], $this->codes($company));
    }

    public function test_legacy_roster_window_companies_keep_their_weekly_off_codes(): void
    {
        $company = $this->company('Synthetic Weekly Off Legacy', ['punch_selection' => 'margin_first_and_last', 'shift_winner' => 'roster', 'non_working_status_code' => 'H', 'non_working_attended_status_code' => 'HP']);

        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => 'O'])
            ->assertUnprocessable()->assertJsonValidationErrors(['non_working_status_code']);
        // Re-sending the stored codes, or omitting them, is accepted and changes nothing.
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['non_working_status_code' => 'H', 'non_working_attended_status_code' => 'HP'])->assertOk();
        $this->putJson('/api/attendance/setup/policy', $this->policy())->assertOk();
        $this->assertSame(['H', 'HP'], $this->codes($company));
        $this->assertSame('margin_first_and_last', AttendancePolicy::query()->where('company_id', $company->id)->value('punch_selection'));
    }

    public function test_configured_codes_calculate_weekly_offs_batch_close_and_hand_off(): void
    {
        $company = $this->company('Synthetic Weekly Off Closing', ['holiday_status_code' => 'H']);
        $worker = $this->employee($company, 'WO-1');
        $absent = $this->employee($company, 'WO-2');
        $shift = $this->shift($company);
        foreach ([$worker, $absent] as $employee) {
            ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
        }
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        foreach (['2026-09-03', '2026-09-11'] as $holiday) { // Thursday, and a Friday weekly off
            $this->putJson('/api/attendance/calendar/days/'.$holiday, ['day_kind' => 'holiday', 'name' => 'Synthetic holiday'])->assertOk();
        }
        foreach (['2026-09-01T09:00:00+06:00', '2026-09-01T18:00:00+06:00', '2026-09-04T10:00:00+06:00', '2026-09-04T14:00:00+06:00'] as $at) {
            app(PunchRecordingRegistry::class)->record($company->id, ['employee_id' => $worker->id, 'identity_value' => $worker->employee_code, 'source_name' => 'synthetic weekly-off test', 'event_at' => $at]);
        }

        // Without weekly-off codes, both Friday weekly offs are refused; holidays use the holiday code.
        $refused = collect($this->postJson('/api/attendance/batches/preview', ['from' => '2026-09-01', 'to' => '2026-09-11'])->assertOk()->json('days'))
            ->filter(fn (array $day): bool => in_array('The company policy has no status for a non-working day.', $day['reasons'] ?? [], true))
            ->map(fn (array $day): string => $day['work_date'])->unique()->values()->all();
        $this->assertSame(['2026-09-04'], $refused);

        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['holiday_status_code' => 'H', 'non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW'])->assertOk();

        $preview = $this->postJson('/api/attendance/batches/preview', ['from' => '2026-09-01', 'to' => '2026-09-11'])->assertOk();
        $this->postJson('/api/attendance/batches', ['from' => '2026-09-01', 'to' => '2026-09-11', 'preview_token' => $preview->json('preview_token'), 'reason' => 'Synthetic weekly-off batch'])->assertOk();

        $this->assertSame([
            '2026-09-01' => ['P', 'A'],
            '2026-09-03' => ['H', 'H'],
            '2026-09-04' => ['OW', 'O'],
            '2026-09-11' => ['H', 'H'],
        ], collect(['2026-09-01', '2026-09-03', '2026-09-04', '2026-09-11'])->mapWithKeys(fn (string $date): array => [$date => [$this->dayStatus($worker, $date), $this->dayStatus($absent, $date)]])->all());
        $this->assertSame(22, AttendanceDayResult::query()->where('company_id', $company->id)->count());

        $period = $this->postJson('/api/attendance/periods', ['period_start' => '2026-09-01', 'period_end' => '2026-09-11'])->assertCreated()->json('period.id');
        $this->postJson('/api/attendance/periods/'.$period.'/finalize')->assertOk();
        $this->postJson('/api/attendance/periods/'.$period.'/payroll-handoff')->assertCreated()
            ->assertJsonPath('employee_count', 2)
            ->assertJsonPath('line_count', 22)
            ->assertJsonPath('present_count', 1)
            ->assertJsonPath('non_working_count', 6)
            ->assertJsonPath('incomplete_count', 15)
            ->assertJsonPath('other_status_count', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function policy(): array
    {
        return ['timezone' => 'Asia/Dhaka', 'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A'];
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function company(string $name, array $policy = []): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::HANDOFF_PERIOD] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create(array_merge([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ], $policy));

        return $company;
    }

    private function shift(Company $company): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }

    private function dayStatus(Employee $employee, string $date): ?string
    {
        return AttendanceDayResult::query()->where('employee_id', $employee->id)->whereDate('work_date', $date)->firstOrFail()->currentVersion?->status_code;
    }

    /**
     * @return list<?string>
     */
    private function codes(Company $company): array
    {
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->firstOrFail();

        return [$policy->non_working_status_code, $policy->non_working_attended_status_code];
    }
}
