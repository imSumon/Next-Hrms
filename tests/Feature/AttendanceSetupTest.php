<?php

namespace Tests\Feature;

use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Auth;
use Tests\EmployeeDatabaseTestCase;

class AttendanceSetupTest extends EmployeeDatabaseTestCase
{
    public function test_a_setup_manager_configures_the_policy_shift_version_and_default_shift_with_audit_events(): void
    {
        $company = $this->company('Harbor Setup Configure');
        $employee = $this->employee($company, 'SYN-SET-1');
        $this->manager($company);

        $this->putJson('/api/attendance/setup/policy', [
            'timezone' => 'Asia/Dhaka',
            'grace_seconds' => 300,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
        ])->assertOk()->assertJsonPath('policy.timezone', 'Asia/Dhaka')->assertJsonPath('policy.shift_winner', 'default');
        $shiftId = $this->postJson('/api/attendance/setup/shifts', ['name' => 'General'])->assertCreated()->json('shifts.0.id');
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', [
            'start_time' => '09:00',
            'end_time' => '17:00',
            'crosses_midnight' => false,
            'effective_from' => '2026-01-01',
        ])->assertCreated()->assertJsonPath('shifts.0.versions.0.start_time', '09:00:00');
        $this->putJson('/api/attendance/setup/assignments/'.$employee->id, ['shift_id' => $shiftId])
            ->assertOk()
            ->assertJsonPath('default_assignments.0.employee_id', $employee->id)
            ->assertJsonPath('default_assignments.0.shift_id', $shiftId);
        $this->putJson('/api/attendance/setup/policy', ['timezone' => 'Asia/Dhaka', 'grace_seconds' => 600, 'late_measured_from' => 'shift_start', 'present_status_code' => 'P', 'incomplete_status_code' => 'A'])->assertOk();

        $policy = AttendancePolicy::query()->where('company_id', $company->id)->sole();
        $this->assertSame(600, $policy->grace_seconds);
        $this->assertSame('first_and_last', $policy->punch_selection);
        $this->assertSame(1, ShiftAssignmentCandidate::query()->where('company_id', $company->id)->where('candidate_kind', 'default')->count());
        $this->assertSame([
            AuditEvent::ACTION_ATTENDANCE_POLICY_CREATED,
            AuditEvent::ACTION_SHIFT_CREATED,
            AuditEvent::ACTION_SHIFT_VERSION_ADDED,
            AuditEvent::ACTION_DEFAULT_SHIFT_ASSIGNED,
            AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED,
        ], AuditEvent::query()->where('company_id', $company->id)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all());
        $update = AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED)->sole();
        $this->assertSame(['grace_seconds' => 300, 'early_threshold_seconds' => 0], $update->previous_value);
        $this->assertSame(['grace_seconds' => 600, 'early_threshold_seconds' => null], $update->new_value);
    }

    public function test_holiday_status_codes_are_saved_with_the_policy_and_the_worked_code_needs_the_holiday_code(): void
    {
        $company = $this->company('Harbor Setup Holiday Codes');
        $this->manager($company);
        $base = ['timezone' => 'Asia/Dhaka', 'present_status_code' => 'P', 'incomplete_status_code' => 'A'];

        $this->putJson('/api/attendance/setup/policy', $base + ['holiday_attended_status_code' => 'HW'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.holiday_status_code.0', 'Set the holiday status code before the holiday-attended status code.');
        $this->putJson('/api/attendance/setup/policy', $base + ['holiday_status_code' => 'H', 'holiday_attended_status_code' => 'HW'])
            ->assertOk()
            ->assertJsonPath('policy.holiday_status_code', 'H')
            ->assertJsonPath('policy.holiday_attended_status_code', 'HW');
        $this->putJson('/api/attendance/setup/policy', $base + ['holiday_status_code' => str_repeat('H', 41)])->assertUnprocessable()->assertJsonValidationErrors(['holiday_status_code']);
        $this->putJson('/api/attendance/setup/policy', $base)->assertOk()->assertJsonPath('policy.holiday_status_code', null);
    }

    public function test_setup_needs_a_session_an_active_membership_and_the_setup_grant_for_that_company(): void
    {
        $company = $this->company('Harbor Setup Guard');
        $other = $this->company('Harbor Setup Guard Other');
        $this->getJson('/api/attendance/setup')->assertUnauthorized();

        $writer = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $writer->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::FINALIZE_PERIOD, AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $writer->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        $this->getJson('/api/attendance/setup')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP);
        $this->putJson('/api/attendance/setup/policy', ['timezone' => 'Asia/Dhaka'])->assertForbidden();
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Blocked'])->assertForbidden();

        $manager = $this->manager($other);
        CompanyMembership::query()->create(['user_id' => $manager->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false]);
        session([CompanyContext::SESSION_KEY => $company->id]);
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Borrowed grant'])->assertForbidden();

        CompanyMembership::query()->where('user_id', $manager->id)->where('company_id', $other->id)->update(['status' => 'inactive']);
        session([CompanyContext::SESSION_KEY => $other->id]);
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Inactive member'])->assertForbidden();

        $this->assertSame(0, Shift::query()->whereIn('company_id', [$company->id, $other->id])->count());
        $this->assertSame(0, AttendancePolicy::query()->whereIn('company_id', [$company->id, $other->id])->count());
    }

    public function test_records_of_another_company_cannot_be_read_or_used_and_company_id_is_refused(): void
    {
        $own = $this->company('Harbor Setup Own');
        $other = $this->company('Harbor Setup Foreign');
        $ownEmployee = $this->employee($own, 'SYN-SET-OWN');
        $foreignEmployee = $this->employee($other, 'SYN-SET-FOREIGN');
        $foreignShift = Shift::query()->create(['company_id' => $other->id, 'name' => 'Foreign']);
        $this->manager($own);

        $this->postJson('/api/attendance/setup/shifts/'.$foreignShift->id.'/versions', $this->version('2026-01-01'))->assertNotFound();
        $this->putJson('/api/attendance/setup/assignments/'.$foreignEmployee->id, ['shift_id' => $foreignShift->id])->assertNotFound();
        $this->putJson('/api/attendance/setup/assignments/'.$ownEmployee->id, ['shift_id' => $foreignShift->id])->assertUnprocessable()->assertJsonValidationErrors(['shift_id']);
        $this->putJson('/api/attendance/setup/policy', ['timezone' => 'Asia/Dhaka', 'company_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Smuggled', 'company_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->putJson('/api/attendance/setup/policy', ['timezone' => 'Asia/Dhaka', 'shift_winner' => 'roster'])->assertUnprocessable()->assertJsonValidationErrors(['shift_winner']);

        $snapshot = $this->getJson('/api/attendance/setup')->assertOk();
        $this->assertSame([], $snapshot->json('shifts'));
        $this->assertNull($snapshot->json('policy'));
        $this->assertSame(0, ShiftVersion::query()->where('company_id', $other->id)->count());
        $this->assertSame(0, ShiftAssignmentCandidate::query()->whereIn('company_id', [$own->id, $other->id])->count());
        $this->assertSame(0, AttendancePolicy::query()->whereIn('company_id', [$own->id, $other->id])->count());
    }

    public function test_invalid_and_overlapping_shift_versions_are_refused_and_an_open_version_is_closed_by_its_successor(): void
    {
        $company = $this->company('Harbor Setup Versions');
        $this->manager($company);
        $shiftId = $this->postJson('/api/attendance/setup/shifts', ['name' => 'Day'])->assertCreated()->json('shifts.0.id');
        $versions = '/api/attendance/setup/shifts/'.$shiftId.'/versions';

        $this->postJson($versions, ['start_time' => '17:00', 'end_time' => '09:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['end_time']);
        $this->postJson($versions, ['start_time' => '09:00', 'end_time' => '17:00', 'crosses_midnight' => true, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['end_time']);
        $this->postJson($versions, ['start_time' => '09:00', 'end_time' => '17:00', 'crosses_midnight' => false, 'effective_from' => '2026-02-01', 'effective_to' => '2026-01-31'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $this->postJson($versions, ['start_time' => '25:00', 'end_time' => '17:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01'])->assertUnprocessable()->assertJsonValidationErrors(['start_time']);
        $this->postJson($versions, ['start_time' => '22:00', 'end_time' => '06:00', 'crosses_midnight' => true, 'effective_from' => '2026-01-01', 'effective_to' => '2026-03-31'])->assertCreated();
        $this->postJson($versions, $this->version('2026-03-01', '2026-04-30'))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($versions, $this->version('2025-12-01', '2026-01-01'))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($versions, $this->version('2026-04-01'))->assertCreated();
        $this->postJson($versions, $this->version('2026-03-15'))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($versions, $this->version('2026-06-01'))->assertCreated();

        $stored = ShiftVersion::query()->where('shift_id', $shiftId)->orderBy('effective_from')->get();
        $this->assertSame(
            [['2026-01-01', '2026-03-31'], ['2026-04-01', '2026-05-31'], ['2026-06-01', null]],
            $stored->map(fn (ShiftVersion $version): array => [$version->effective_from->toDateString(), $version->effective_to?->toDateString()])->all(),
        );
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_SHIFT_VERSION_CLOSED)->count());
        $this->assertSame(3, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_SHIFT_VERSION_ADDED)->count());
    }

    public function test_calculated_and_finalized_attendance_is_protected_from_new_versions(): void
    {
        $company = $this->company('Harbor Setup History');
        $employee = $this->employee($company, 'SYN-SET-HIST');
        $user = $this->manager($company);
        $shiftId = $this->configure($company, $employee);
        $this->punch($company, $employee, '2026-09-02T09:00:00+06:00');
        $this->punch($company, $employee, '2026-09-02T17:00:00+06:00');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated();
        $original = ShiftVersion::query()->where('shift_id', $shiftId)->sole();
        $versions = '/api/attendance/setup/shifts/'.$shiftId.'/versions';

        $this->postJson($versions, $this->version('2026-09-01'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.effective_from.0', 'Attendance has already been calculated on or after 2026-09-01 with the current version. Choose a later start date.');
        $this->assertNull($original->fresh()->effective_to);

        AttendancePeriod::query()->create([
            'company_id' => $company->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'period_state' => 'finalized',
            'finalized_by_user_id' => $user->id,
            'finalized_at' => now(),
        ]);
        $this->postJson($versions, $this->version('2026-10-15'))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertNull($original->fresh()->effective_to);

        $this->postJson($versions, $this->version('2026-11-01'))->assertCreated();
        $this->assertSame('2026-10-31', $original->fresh()->effective_to->toDateString());
        $result = AttendanceDayResultVersion::query()->where('company_id', $company->id)->sole();
        $this->assertSame($original->id, $result->shift_version_id);
        $this->assertFalse(collect(app('router')->getRoutes()->getRoutes())->contains(fn ($route): bool => str_starts_with($route->uri(), 'api/attendance/setup') && array_intersect($route->methods(), ['PATCH', 'DELETE']) !== []));
    }

    public function test_attendance_is_calculated_with_the_shift_version_configured_for_each_date(): void
    {
        $company = $this->company('Harbor Setup Calculate');
        $employee = $this->employee($company, 'SYN-SET-CALC');
        $this->manager($company);
        $shiftId = $this->configure($company, $employee);
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', [
            'start_time' => '10:00',
            'end_time' => '18:00',
            'crosses_midnight' => false,
            'effective_from' => '2026-10-01',
        ])->assertCreated();
        $this->punch($company, $employee, '2026-09-02T09:10:00+06:00');
        $this->punch($company, $employee, '2026-09-02T17:00:00+06:00');
        $this->punch($company, $employee, '2026-10-05T10:10:00+06:00');

        $september = $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated();
        $october = $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-10-05'])->assertCreated();

        $september = collect($september->json('versions'))->last();
        $october = collect($october->json('versions'))->last();
        $this->assertSame(600, $september['late_seconds']);
        $this->assertFalse($september['incomplete']);
        $this->assertSame('P', $september['status_code']);
        $this->assertSame(600, $october['late_seconds']);
        $this->assertTrue($october['incomplete']);
        $this->assertSame('A', $october['status_code']);
        $versions = ShiftVersion::query()->where('shift_id', $shiftId)->orderBy('effective_from')->pluck('id')->all();
        $this->assertSame([$versions[0], $versions[1]], [$september['shift_version_id'], $october['shift_version_id']]);
    }

    private function configure(Company $company, Employee $employee): string
    {
        $this->putJson('/api/attendance/setup/policy', [
            'timezone' => 'Asia/Dhaka',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
        ])->assertOk();
        $shiftId = $this->postJson('/api/attendance/setup/shifts', ['name' => 'General'])->assertCreated()->json('shifts.0.id');
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', $this->version('2026-01-01'))->assertCreated();
        $this->putJson('/api/attendance/setup/assignments/'.$employee->id, ['shift_id' => $shiftId])->assertOk();

        return $shiftId;
    }

    /**
     * @return array{start_time: string, end_time: string, crosses_midnight: bool, effective_from: string, effective_to: ?string}
     */
    private function version(string $from, ?string $to = null): array
    {
        return ['start_time' => '09:00', 'end_time' => '17:00', 'crosses_midnight' => false, 'effective_from' => $from, 'effective_to' => $to];
    }

    private function manager(Company $company): User
    {
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);

        return $user;
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        $this->assertNotNull(Auth::id());
        app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic attendance setup test',
            'event_at' => $eventAt,
        ]);
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]));
    }
}
