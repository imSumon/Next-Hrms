<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Punch\PunchRecordingRegistry;
use Tests\EmployeeDatabaseTestCase;

/**
 * PUNCH-CONF-002 (revised, PO 2026-12-05): near-duplicate punches are suppressed
 * only during attendance calculation, only when the company enables it, with a
 * deterministic anchored grouping and the ignored raw punches recorded as evidence.
 */
class DuplicatePunchSuppressionTest extends EmployeeDatabaseTestCase
{
    public function test_suppression_is_off_by_default_and_every_punch_is_used(): void
    {
        $company = $this->company('Synthetic Dup Off');
        $employee = $this->employee($company, 'DO-1');
        $this->dayShift($company, $employee);
        $in = $this->punch($company, $employee, '2026-09-02T08:00:00+06:00');
        $this->punch($company, $employee, '2026-09-02T08:00:01+06:00');

        $result = $this->calculate($employee, '2026-09-02');

        $this->assertSame(0, $this->getJson('/api/attendance/setup')->assertOk()->json('policy.duplicate_punch_seconds'));
        $this->assertSame($in->id, $result['selected_in_event_id']);
        $this->assertNotNull($result['selected_out_event_id']);
        $this->assertNull($result['ignored_duplicate_event_ids']);
    }

    public function test_each_group_keeps_a_representative_and_first_and_last_selection_is_unchanged(): void
    {
        $company = $this->company('Synthetic Dup Groups', 60);
        $employee = $this->employee($company, 'DG-1');
        $this->dayShift($company, $employee);
        $in = $this->punch($company, $employee, '2026-09-02T08:00:00+06:00');
        $inRepeat = $this->punch($company, $employee, '2026-09-02T08:00:01+06:00');
        $outEarly = $this->punch($company, $employee, '2026-09-02T17:00:00+06:00');
        $out = $this->punch($company, $employee, '2026-09-02T17:00:30+06:00');

        $result = $this->calculate($employee, '2026-09-02');

        $this->assertSame([$in->id, $out->id], [$result['selected_in_event_id'], $result['selected_out_event_id']]);
        $this->assertEqualsCanonicalizing([$inRepeat->id, $outEarly->id], $result['ignored_duplicate_event_ids']);
        $this->assertFalse($result['incomplete']);
        $this->assertSame(4, PunchEvent::query()->where('company_id', $company->id)->count(), 'Raw punches are never changed.');
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $result['id'])->where('action_kind', 'attendance_day_calculated')->sole();
        $this->assertEqualsCanonicalizing([$inRepeat->id, $outEarly->id], $audit->new_value['ignored_duplicate_event_ids']);
    }

    public function test_punches_all_within_the_window_become_a_single_punch(): void
    {
        $company = $this->company('Synthetic Dup Single', 60);
        $employee = $this->employee($company, 'DS-1');
        $this->dayShift($company, $employee);
        $first = $this->punch($company, $employee, '2026-09-02T12:54:32+06:00');
        $second = $this->punch($company, $employee, '2026-09-02T12:54:33+06:00');

        $result = $this->calculate($employee, '2026-09-02');

        $this->assertTrue($result['incomplete']);
        $this->assertSame([$second->id], $result['ignored_duplicate_event_ids']);
        $this->assertContains($first->id, array_filter([$result['selected_in_event_id'], $result['selected_out_event_id'], $result['unclassified_event_id']]));
    }

    public function test_the_window_is_inclusive_and_groups_are_anchored_on_their_first_punch(): void
    {
        $company = $this->company('Synthetic Dup Anchor', 60);
        $outside = $this->employee($company, 'DA-1');
        $anchored = $this->employee($company, 'DA-2');
        $this->dayShift($company, $outside);
        $this->dayShift($company, $anchored);
        $this->punch($company, $outside, '2026-09-02T08:00:00+06:00');
        $this->punch($company, $outside, '2026-09-02T08:01:01+06:00');
        $this->punch($company, $anchored, '2026-09-02T08:00:00+06:00');
        $middle = $this->punch($company, $anchored, '2026-09-02T08:00:50+06:00');
        $last = $this->punch($company, $anchored, '2026-09-02T08:01:40+06:00');

        $apart = $this->calculate($outside, '2026-09-02');
        $chain = $this->calculate($anchored, '2026-09-02');

        $this->assertNull($apart['ignored_duplicate_event_ids'], '61 seconds apart is outside a 60-second window.');
        $this->assertFalse($apart['incomplete']);
        // 08:00:50 is within 60 s of the anchor 08:00:00; 08:01:40 is 100 s from it and starts a new group.
        $this->assertSame([$middle->id], $chain['ignored_duplicate_event_ids']);
        $this->assertSame($last->id, $chain['selected_out_event_id']);
    }

    public function test_the_setting_is_validated_and_a_change_is_audited(): void
    {
        $company = $this->company('Synthetic Dup Setting');
        $base = ['timezone' => 'Asia/Dhaka', 'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A'];

        $this->putJson('/api/attendance/setup/policy', $base + ['duplicate_punch_seconds' => 601])->assertUnprocessable()->assertJsonValidationErrors(['duplicate_punch_seconds']);
        $this->putJson('/api/attendance/setup/policy', $base + ['duplicate_punch_seconds' => 1.5])->assertUnprocessable()->assertJsonValidationErrors(['duplicate_punch_seconds']);
        $this->putJson('/api/attendance/setup/policy', $base + ['duplicate_punch_seconds' => -1])->assertUnprocessable()->assertJsonValidationErrors(['duplicate_punch_seconds']);
        $this->putJson('/api/attendance/setup/policy', $base + ['duplicate_punch_seconds' => 90])->assertOk();
        $this->putJson('/api/attendance/setup/policy', $base)->assertOk();

        $this->assertSame(90, $this->getJson('/api/attendance/setup')->assertOk()->json('policy.duplicate_punch_seconds'), 'An omitted value keeps the stored one.');
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->sole();
        $this->assertSame(['duplicate_punch_seconds' => 0], $audit->previous_value);
        $this->assertSame(['duplicate_punch_seconds' => 90], $audit->new_value);
    }

    private function company(string $name, int $duplicateSeconds = 0): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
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
        ] + ($duplicateSeconds > 0 ? ['duplicate_punch_seconds' => $duplicateSeconds] : []));

        return $company;
    }

    private function dayShift(Company $company, Employee $employee): void
    {
        static $shifts = [];
        if (! isset($shifts[$company->id])) {
            $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => 'Day'])->assertCreated()->json('shifts'))->firstWhere('name', 'Day')['id'];
            $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', [
                'start_time' => '08:00', 'end_time' => '17:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01',
                'punch_before_start_minutes' => 120, 'punch_after_end_minutes' => 120,
            ])->assertCreated();
            $shifts[$company->id] = $shiftId;
        }
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $shifts[$company->id], 'effective_from' => '2026-01-01'])->assertCreated();
    }

    private function punch(Company $company, Employee $employee, string $eventAt): PunchEvent
    {
        return app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic duplicate test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('versions'))->last();
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }
}
