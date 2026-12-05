<?php

namespace Tests\Feature;

use App\Models\AttendanceCorrection;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-FIX-02 (B2) on synthetic data: correction and missing-punch request settings through the
 * supported policy save. They only allow requests; every operational permission stays separate.
 */
class AttendanceRequestSettingsTest extends EmployeeDatabaseTestCase
{
    public function test_an_authorized_manager_enables_and_disables_both_settings_with_audit(): void
    {
        $f = $this->fixture('Synthetic Settings Save');
        $this->actAs($f['manager'], $f['company']);

        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => 'status_code', 'missing_punch_requests' => true])
            ->assertOk()->assertJsonPath('policy.correction_fields', 'status_code')->assertJsonPath('policy.missing_punch_requests', true);
        $audit = AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->sole();
        $this->assertSame(['correction_fields' => '', 'missing_punch_requests' => false], $audit->previous_value);
        $this->assertSame(['correction_fields' => 'status_code', 'missing_punch_requests' => true], $audit->new_value);
        $this->assertSame($f['manager']->id, $audit->acting_user_id);

        // No-op: the same values (or omitting them) write no audit event and change nothing else.
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => 'status_code', 'missing_punch_requests' => true])->assertOk();
        $this->putJson('/api/attendance/setup/policy', $this->policy())->assertOk()
            ->assertJsonPath('policy.correction_fields', 'status_code')->assertJsonPath('policy.missing_punch_requests', true)
            ->assertJsonPath('policy.grace_seconds', 600)->assertJsonPath('policy.non_working_status_code', 'W');
        $this->assertSame(1, AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->count());

        // Disabling: empty correction fields (sent as null by the form) and false.
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => '', 'missing_punch_requests' => false])
            ->assertOk()->assertJsonPath('policy.correction_fields', '')->assertJsonPath('policy.missing_punch_requests', false);
        $policy = AttendancePolicy::query()->where('company_id', $f['company']->id)->sole();
        $this->assertSame(['W', 'WP', 600, 'P', 'A'], [$policy->non_working_status_code, $policy->non_working_attended_status_code, $policy->grace_seconds, $policy->present_status_code, $policy->incomplete_status_code]);
    }

    public function test_unsupported_values_unauthorized_members_and_other_companies_are_refused(): void
    {
        $f = $this->fixture('Synthetic Settings Refused');
        $this->actAs($f['manager'], $f['company']);
        foreach (['remarks', 'in_time', 'status_code,remarks'] as $value) {
            $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => $value])->assertUnprocessable()->assertJsonValidationErrors(['correction_fields']);
        }
        foreach (['yes', 'enabled', 2, [true]] as $value) {
            $this->putJson('/api/attendance/setup/policy', $this->policy() + ['missing_punch_requests' => $value])->assertUnprocessable()->assertJsonValidationErrors(['missing_punch_requests']);
        }

        // A punch-recording writer without manage_attendance_setup cannot change the settings.
        $this->actAs($f['writer'], $f['company']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['missing_punch_requests' => true])->assertForbidden();

        // A manager of another company changes only that company.
        $other = $this->fixture('Synthetic Settings Other');
        $this->actAs($other['manager'], $other['company']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['company_id' => $f['company']->id, 'missing_punch_requests' => true])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['missing_punch_requests' => true])->assertOk();
        $this->assertFalse((bool) AttendancePolicy::query()->where('company_id', $f['company']->id)->value('missing_punch_requests'));
        $this->assertTrue((bool) AttendancePolicy::query()->where('company_id', $other['company']->id)->value('missing_punch_requests'));
    }

    public function test_disabled_settings_refuse_requests_and_enabling_grants_no_operational_permission(): void
    {
        $f = $this->fixture('Synthetic Settings Enforcement');
        $this->actAs($f['writer'], $f['company']);
        $this->correction($f['employee'])->assertUnprocessable()->assertJsonPath('errors.field_key.0', 'This company has not allowed a status correction.');
        $this->missingPunch($f['employee'])->assertUnprocessable()->assertJsonPath('errors.punch_side.0', 'This company has not allowed missing-punch requests.');

        $this->actAs($f['manager'], $f['company']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => 'status_code', 'missing_punch_requests' => true])->assertOk();
        // The setup manager still holds no writer or decision permission.
        $this->correction($f['employee'])->assertForbidden();
        $this->getJson('/api/attendance/corrections')->assertForbidden();

        $this->actAs($f['writer'], $f['company']);
        $id = $this->correction($f['employee'])->assertCreated()->json('id');
        $this->missingPunch($f['other'])->assertCreated();
        // The writer cannot decide (H9), even with corrections enabled.
        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'approved'])->assertForbidden();
    }

    public function test_disabling_keeps_pending_requests_decidable_and_unchanged(): void
    {
        $f = $this->fixture('Synthetic Settings Pending');
        $this->actAs($f['manager'], $f['company']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => 'status_code'])->assertOk();
        $this->actAs($f['writer'], $f['company']);
        $id = $this->correction($f['employee'])->assertCreated()->json('id');

        $this->actAs($f['manager'], $f['company']);
        $this->putJson('/api/attendance/setup/policy', $this->policy() + ['correction_fields' => ''])->assertOk();
        $this->assertSame('submitted', AttendanceCorrection::query()->find($id)->correction_state);

        // New requests are refused; the pending one is still decided by an independent decider.
        $this->actAs($f['writer'], $f['company']);
        $this->correction($f['other'])->assertUnprocessable();
        $decider = $this->signInFor($f['company'], false);
        $this->grantCorrectionDecision($f['company'], $decider);
        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'rejected'])->assertOk()->assertJsonPath('correction_state', 'rejected');
    }

    /**
     * @return array<string, mixed>
     */
    private function policy(): array
    {
        return ['timezone' => 'Asia/Dhaka', 'grace_seconds' => 600, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A'];
    }

    /**
     * @return array{company: Company, manager: User, writer: User, employee: Employee, other: Employee}
     */
    private function fixture(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $writer = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $writer->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePolicy::query()->create([
            'company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last',
            'grace_seconds' => 600, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A',
            'non_working_status_code' => 'W', 'non_working_attended_status_code' => 'WP', 'correction_fields' => '', 'missing_punch_requests' => false,
        ]);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '17:30', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
        $employees = [];
        foreach (['SYN-SET-1', 'SYN-SET-2'] as $code) {
            $employee = $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]));
            ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
            $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated();
            $employees[] = $employee;
        }
        $manager = $this->signInFor($company, false);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $manager->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);

        return ['company' => $company, 'manager' => $manager, 'writer' => $writer, 'employee' => $employees[0], 'other' => $employees[1]];
    }

    private function actAs(User $user, Company $company): void
    {
        $this->actingAs($user)->withSession([\App\Tenancy\CompanyContext::SESSION_KEY => $company->id]);
    }

    private function correction(Employee $employee): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'status_code' => 'P', 'reason' => 'Synthetic correction']);
    }

    private function missingPunch(Employee $employee): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/missing-punch-requests', ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'punch_side' => 'in', 'requested_event_at' => '2026-09-02T09:05:00+06:00', 'reason' => 'Synthetic missing punch']);
    }
}
