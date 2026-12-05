<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Punch\PunchRecordingRegistry;
use Tests\EmployeeDatabaseTestCase;

/**
 * D-VTL-CODES (PO 2026-12-05): weekly off and holiday may share display codes
 * (H / HP, as in the legacy VTL system) without losing the internal day kind
 * that payroll and reports use.
 */
class SharedNonWorkingStatusCodesTest extends EmployeeDatabaseTestCase
{
    public function test_shared_display_codes_keep_weekly_off_and_holiday_apart(): void
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Shared Codes', 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last',
            'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'correction_fields' => '',
        ]);
        // The VTL mapping, saved through the audited policy endpoint.
        $this->putJson('/api/attendance/setup/policy', [
            'timezone' => 'Asia/Dhaka', 'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0,
            'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'holiday_status_code' => 'H', 'holiday_attended_status_code' => 'HP',
            'non_working_status_code' => 'H', 'non_working_attended_status_code' => 'HP',
        ])->assertOk();
        $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => 'Day'])->assertCreated()->json('shifts'))->firstWhere('name', 'Day')['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', ['start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01', 'punch_before_start_minutes' => 90, 'punch_after_end_minutes' => 120])->assertCreated();
        $employee = $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-SC-1', 'display_name' => 'Synthetic SC 1']));
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $shiftId, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->postJson('/api/attendance/calendar/weekly-off-rules', ['weekday' => 5, 'effective_from' => '2026-01-01'])->assertCreated();
        $this->putJson('/api/attendance/calendar/days/2026-11-07', ['day_kind' => 'holiday', 'name' => 'Synthetic holiday'])->assertOk();
        foreach (['2026-11-13T09:00:00+06:00', '2026-11-13T18:00:00+06:00', '2026-11-07T09:00:00+06:00', '2026-11-07T18:00:00+06:00', '2026-11-09T09:00:00+06:00', '2026-11-09T18:00:00+06:00'] as $at) {
            app(PunchRecordingRegistry::class)->record($company->id, ['employee_id' => $employee->id, 'identity_value' => $employee->employee_code, 'source_name' => 'synthetic shared codes', 'event_at' => $at]);
        }

        $days = [];
        foreach (['2026-11-06' => 'weekly off, absent', '2026-11-13' => 'weekly off, worked', '2026-11-07' => 'holiday, worked', '2026-11-14' => 'holiday-free Saturday, absent', '2026-11-09' => 'working, present'] as $date => $label) {
            $version = collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $date])->assertCreated()->json('versions'))->last();
            $days[$label] = [$version['status_code'], $version['day_kind']];
        }
        $this->putJson('/api/attendance/calendar/days/2026-11-21', ['day_kind' => 'holiday', 'name' => 'Synthetic holiday 2'])->assertOk();
        $version = collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-11-21'])->assertCreated()->json('versions'))->last();
        $days['holiday, absent'] = [$version['status_code'], $version['day_kind']];

        $this->assertSame([
            'weekly off, absent' => ['H', 'weekly_off'],
            'weekly off, worked' => ['HP', 'weekly_off'],
            'holiday, worked' => ['HP', 'holiday'],
            'holiday-free Saturday, absent' => ['A', 'working'],
            'working, present' => ['P', 'working'],
            'holiday, absent' => ['H', 'holiday'],
        ], $days);
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->sole();
        $this->assertSame(['worked', 'not_worked', 'worked', 'not_worked'], [
            $policy->nonWorkingOutcome('weekly_off', 'HP'), $policy->nonWorkingOutcome('weekly_off', 'H'),
            $policy->nonWorkingOutcome('holiday', 'HP'), $policy->nonWorkingOutcome('holiday', 'H'),
        ]);
    }
}
