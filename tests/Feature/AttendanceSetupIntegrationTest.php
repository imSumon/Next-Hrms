<?php

namespace Tests\Feature;

use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\DeviceEventIngestion;
use App\Tenancy\CompanyContext;
use Tests\EmployeeDatabaseTestCase;

/**
 * End-to-end ATT-SETUP-01 flow on synthetic data only: company setup, shifts,
 * versions, default assignments, card identities, device punches through the
 * ingestion boundary, day calculation and the audit trail.
 */
class AttendanceSetupIntegrationTest extends EmployeeDatabaseTestCase
{
    private int $sourceRow = 990000000;

    public function test_the_full_setup_to_day_result_flow_for_day_late_missing_and_overnight_attendance(): void
    {
        $flow = $this->configuredCompany('Synthetic Setup Flow');

        $normal = $this->calculate($flow['general_a'], '2026-09-02');
        $late = $this->calculate($flow['general_b'], '2026-09-02');
        $missing = $this->calculate($flow['general_b'], '2026-09-03');
        $overnight = $this->calculate($flow['night'], '2026-09-02');

        $this->assertSame(['P', false, 0, 0], [$normal['status_code'], $normal['incomplete'], $normal['late_seconds'], $normal['early_seconds']]);
        $this->assertSame($flow['versions']['general'], $normal['shift_version_id']);
        $this->assertSame($flow['events']['a_in'], $normal['selected_in_event_id']);
        $this->assertSame($flow['events']['a_out'], $normal['selected_out_event_id']);

        $this->assertSame(['P', false, 1200, 0], [$late['status_code'], $late['incomplete'], $late['late_seconds'], $late['early_seconds']]);

        $this->assertSame(['A', true, 0], [$missing['status_code'], $missing['incomplete'], $missing['late_seconds']]);
        $this->assertNull($missing['selected_out_event_id']);
        $this->assertNull($missing['early_seconds']);

        $this->assertSame(['P', false, 600, 120], [$overnight['status_code'], $overnight['incomplete'], $overnight['late_seconds'], $overnight['early_seconds']]);
        $this->assertSame($flow['versions']['night'], $overnight['shift_version_id']);
        $this->assertSame($flow['events']['night_out'], $overnight['selected_out_event_id']);

        $this->assertSame(2, Department::query()->where('company_id', $flow['company']->id)->count());
        $this->assertSame(8, PunchEvent::query()->where('company_id', $flow['company']->id)->where('source_name', (string) config('attendance.device_log.source_name'))->count());
        $this->assertSame(4, AttendanceDayResultVersion::query()->where('company_id', $flow['company']->id)->count());

        $actions = AuditEvent::query()->where('company_id', $flow['company']->id)->pluck('action_kind')->countBy()->all();
        $this->assertSame(1, $actions[AuditEvent::ACTION_ATTENDANCE_POLICY_CREATED] ?? 0);
        $this->assertSame(2, $actions[AuditEvent::ACTION_SHIFT_CREATED] ?? 0);
        $this->assertSame(2, $actions[AuditEvent::ACTION_SHIFT_VERSION_ADDED] ?? 0);
        $this->assertSame(3, $actions[AuditEvent::ACTION_DEFAULT_SHIFT_ASSIGNED] ?? 0);
        $this->assertSame(3, $actions[AuditEvent::ACTION_PUNCH_IDENTITY_REGISTERED] ?? 0);
        $this->assertSame(8, $actions[AuditEvent::ACTION_PUNCH_EVENT_RECORDED] ?? 0);
        $this->assertSame(4, $actions['attendance_day_calculated'] ?? 0);
        $this->assertSame($flow['user']->id, AuditEvent::query()->where('company_id', $flow['company']->id)->distinct()->sole(['acting_user_id'])->acting_user_id);
    }

    public function test_a_later_version_applies_from_its_start_and_overlapping_or_backdated_versions_are_refused(): void
    {
        $flow = $this->configuredCompany('Synthetic Setup Versions');
        $this->calculate($flow['general_a'], '2026-09-02');
        $versions = '/api/attendance/setup/shifts/'.$flow['shifts']['general'].'/versions';

        $this->postJson($versions, $this->version('09:30', '18:30', false, '2026-09-01'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
        $this->postJson($versions, $this->version('09:30', '18:30', false, '2026-10-01'))->assertCreated();
        $this->postJson($versions, $this->version('08:00', '17:00', false, '2026-09-20', '2026-10-10'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);

        $this->ingest('SYNSETUP-A', '2026-10-05T09:40:00+06:00');
        $this->ingest('SYNSETUP-A', '2026-10-05T18:30:00+06:00');
        $october = $this->calculate($flow['general_a'], '2026-10-05');
        $september = AttendanceDayResultVersion::query()->where('company_id', $flow['company']->id)->whereDate('work_date', '2026-09-02')->sole();

        $later = ShiftVersion::query()->where('shift_id', $flow['shifts']['general'])->whereDate('effective_from', '2026-10-01')->sole();
        $this->assertSame($later->id, $october['shift_version_id']);
        $this->assertSame(600, $october['late_seconds']);
        $this->assertSame($flow['versions']['general'], $september->shift_version_id);
        $this->assertSame('2026-09-30', ShiftVersion::query()->find($flow['versions']['general'])->effective_to->toDateString());
    }

    public function test_members_without_the_required_grant_are_refused_setup_and_calculation(): void
    {
        $flow = $this->configuredCompany('Synthetic Setup Refusal');
        $clerk = $this->signInFor($flow['company'], false);

        $this->getJson('/api/attendance/setup')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP);
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Unauthorized'])->assertForbidden();
        $this->putJson('/api/attendance/setup/assignments/'.$flow['general_a']->id, ['shift_id' => $flow['shifts']['night']])->assertForbidden();
        $this->postJson('/api/attendance/day-results', ['employee_id' => $flow['general_a']->id, 'work_date' => '2026-09-02'])->assertForbidden();
        $this->postJson('/api/punch-identities', ['employee_id' => $flow['general_a']->id, 'identity_value' => 'SYNSETUP-X', 'effective_from' => '2026-01-01T00:00:00+06:00'])->assertForbidden();

        PunchRecordingWriter::query()->insert(['user_id' => $clerk->id, 'company_id' => $flow['company']->id, 'authorized_at' => now()]);
        $this->postJson('/api/attendance/setup/shifts', ['name' => 'Writer only'])->assertForbidden();

        auth()->logout();
        $this->getJson('/api/attendance/setup')->assertUnauthorized();
        $this->assertSame(2, Shift::query()->where('company_id', $flow['company']->id)->count());
        $this->assertSame(0, AttendanceDayResultVersion::query()->where('company_id', $flow['company']->id)->count());
    }

    public function test_another_companys_setup_employees_and_punches_stay_isolated(): void
    {
        $own = $this->configuredCompany('Synthetic Setup Own');
        $other = $this->configuredCompany('Synthetic Setup Other', 'SYNOTHER');

        $snapshot = $this->getJson('/api/attendance/setup')->assertOk();
        $this->assertSame('Synthetic Setup Other', $snapshot->json('company_name'));
        $this->assertSame([], array_intersect(collect($snapshot->json('shifts'))->pluck('id')->all(), array_values($own['shifts'])));
        $this->assertNotContains($own['general_a']->id, collect($snapshot->json('default_assignments'))->pluck('employee_id')->all());

        $this->postJson('/api/attendance/setup/shifts/'.$own['shifts']['general'].'/versions', $this->version('09:00', '18:00', false, '2027-01-01'))->assertNotFound();
        $this->putJson('/api/attendance/setup/assignments/'.$own['general_a']->id, ['shift_id' => $other['shifts']['general']])->assertNotFound();
        $this->putJson('/api/attendance/setup/assignments/'.$other['general_a']->id, ['shift_id' => $own['shifts']['general']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shift_id']);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $own['general_a']->id, 'work_date' => '2026-09-02'])->assertUnprocessable();
        $this->assertSame(0, AttendanceDayResultVersion::query()->where('company_id', $own['company']->id)->count());

        $this->app->instance(CompanyContext::class, new CompanyContext($other['company']->id));
        $result = app(DeviceEventIngestion::class)->ingest($this->sourceId(), 'SYNSETUP-A', '2026-09-04T09:00:00+06:00');
        $this->app->forgetInstance(CompanyContext::class);
        $this->assertSame(DeviceEventIngestion::UNMAPPED, $result['outcome']);
        $this->assertSame(0, PunchEvent::query()->where('company_id', $other['company']->id)->whereHas('identity', fn ($query) => $query->where('identity_value', 'SYNSETUP-A'))->count());
    }

    /**
     * One synthetic company configured end to end through the HTTP API and the
     * device ingestion boundary. The signed-in HR user holds the setup grant,
     * the punch-recording writer grant and the organization-master flag.
     *
     * @return array{company: Company, user: User, general_a: Employee, general_b: Employee, night: Employee, shifts: array{general: string, night: string}, versions: array{general: string, night: string}, events: array<string, string>}
     */
    private function configuredCompany(string $name, string $cardPrefix = 'SYNSETUP'): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false, 'active', true);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);

        $this->postJson('/api/departments', ['name' => 'Synthetic Operations', 'status' => 'Active'])->assertCreated();
        $this->postJson('/api/departments', ['name' => 'Synthetic Night Desk', 'status' => 'Active'])->assertCreated();
        $generalA = $this->employee($company, $cardPrefix.'-EMP-A');
        $generalB = $this->employee($company, $cardPrefix.'-EMP-B');
        $night = $this->employee($company, $cardPrefix.'-EMP-N');

        $this->putJson('/api/attendance/setup/policy', [
            'timezone' => 'Asia/Dhaka',
            'grace_seconds' => 300,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
        ])->assertOk()->assertJsonPath('policy.timezone', 'Asia/Dhaka');
        $generalShift = $this->postJson('/api/attendance/setup/shifts', ['name' => 'General'])->assertCreated()->json('shifts.0.id');
        $nightShift = collect($this->postJson('/api/attendance/setup/shifts', ['name' => 'Night'])->assertCreated()->json('shifts'))->firstWhere('name', 'Night')['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$generalShift.'/versions', $this->version('09:00', '18:00', false, '2026-01-01'))->assertCreated();
        $this->postJson('/api/attendance/setup/shifts/'.$nightShift.'/versions', $this->version('22:00', '06:00', true, '2026-01-01'))->assertCreated();
        $this->putJson('/api/attendance/setup/assignments/'.$generalA->id, ['shift_id' => $generalShift])->assertOk();
        $this->putJson('/api/attendance/setup/assignments/'.$generalB->id, ['shift_id' => $generalShift])->assertOk();
        $this->putJson('/api/attendance/setup/assignments/'.$night->id, ['shift_id' => $nightShift])->assertOk();

        foreach ([[$generalA, $cardPrefix.'-A'], [$generalB, $cardPrefix.'-B'], [$night, $cardPrefix.'-N']] as [$employee, $card]) {
            $this->postJson('/api/punch-identities', [
                'employee_id' => $employee->id,
                'identity_value' => $card,
                'effective_from' => '2026-01-01T00:00:00+06:00',
            ])->assertCreated();
        }

        $events = [
            'a_in' => $this->ingest($cardPrefix.'-A', '2026-09-02T08:55:00+06:00'),
            'a_mid' => $this->ingest($cardPrefix.'-A', '2026-09-02T13:00:00+06:00'),
            'a_out' => $this->ingest($cardPrefix.'-A', '2026-09-02T18:05:00+06:00'),
            'b_in' => $this->ingest($cardPrefix.'-B', '2026-09-02T09:20:00+06:00'),
            'b_out' => $this->ingest($cardPrefix.'-B', '2026-09-02T18:00:00+06:00'),
            'b_only' => $this->ingest($cardPrefix.'-B', '2026-09-03T09:00:00+06:00'),
            'night_in' => $this->ingest($cardPrefix.'-N', '2026-09-02T22:10:00+06:00'),
        ];
        $events['night_out'] = $this->ingest($cardPrefix.'-N', '2026-09-03T05:58:00+06:00');

        $versions = ShiftVersion::query()->where('company_id', $company->id)->get()->keyBy('shift_id');

        return [
            'company' => $company,
            'user' => $user,
            'general_a' => $generalA,
            'general_b' => $generalB,
            'night' => $night,
            'shifts' => ['general' => $generalShift, 'night' => $nightShift],
            'versions' => ['general' => $versions[$generalShift]->id, 'night' => $versions[$nightShift]->id],
            'events' => $events,
        ];
    }

    private function ingest(string $card, string $eventAt): string
    {
        $companyId = session(CompanyContext::SESSION_KEY);
        $this->app->instance(CompanyContext::class, new CompanyContext((string) $companyId));
        $result = app(DeviceEventIngestion::class)->ingest($this->sourceId(), $card, $eventAt);
        $this->app->forgetInstance(CompanyContext::class);
        $this->assertSame(DeviceEventIngestion::RECORDED, $result['outcome'], (string) $result['message']);

        return (string) $result['event_id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate): array
    {
        $response = $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated();

        return collect($response->json('versions'))->last();
    }

    private function sourceId(): string
    {
        $this->sourceRow++;

        return 'all_att_log:'.$this->sourceRow;
    }

    /**
     * @return array{start_time: string, end_time: string, crosses_midnight: bool, effective_from: string, effective_to: ?string}
     */
    private function version(string $start, string $end, bool $crossesMidnight, string $from, ?string $to = null): array
    {
        return ['start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crossesMidnight, 'effective_from' => $from, 'effective_to' => $to];
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]));
    }
}
