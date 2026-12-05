<?php

namespace Tests\Feature;

use App\Attendance\DeviceSyncHistory;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchIdentity;
use App\Models\PunchRecordingWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-SYNC-02: Attendance Dashboard synchronization — history in the existing audit
 * storage, a retry-safe suggested range (no skipping cursor), and biometric vs GEO
 * freshness kept apart from connectivity failures. Synthetic data only.
 */
class DeviceSyncDashboardTest extends EmployeeDatabaseTestCase
{
    private ?string $fixturePath = null;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('device_log_fixture');
        DB::purge('device_log_fixture_setup');
        if ($this->fixturePath !== null && is_file($this->fixturePath)) {
            @unlink($this->fixturePath);
        }
        parent::tearDown();
    }

    public function test_status_separates_biometric_and_geo_relays_and_blocks_sync_without_a_time_basis(): void
    {
        $this->scenario();

        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();

        $this->assertSame('ok', $status->json('freshness.connectivity'));
        $this->assertTrue($status->json('freshness.relays_split'));
        $this->assertSame('2026-09-02 09:05:00', $status->json('freshness.biometric.latest_wall_time'));
        $this->assertSame('delayed', $status->json('freshness.biometric.status'));
        $this->assertSame('2026-09-02 17:30:00', $status->json('freshness.geo.latest_wall_time'));
        $this->assertSame('scheduled', $status->json('freshness.geo.status'));
        $this->assertSame('2026-09-03 10:00', $status->json('freshness.geo.last_scheduled_relay'));
        $this->assertSame('2026-09-03 18:00', $status->json('freshness.geo.next_scheduled_relay'));
        $this->assertNull($status->json('last_successful_sync'));
        $this->assertNull($status->json('suggested_range.from'));
        $this->assertFalse($status->json('time_basis_approved'));
        $this->assertFalse($status->json('sync_enabled'));
        $this->assertStringContainsString('D-SYNC-03', (string) $status->json('sync_blocked_reason'));
        $this->assertFalse($status->json('automatic_sync.enabled'));
    }

    public function test_a_confirmed_run_is_kept_in_audit_storage_and_failed_rows_stay_in_the_next_range(): void
    {
        Http::preventStrayRequests(); // NREE never calls the upstream relay.
        $setup = $this->scenario();
        config(['attendance.device_log.time_basis.biometric' => 'Asia/Dhaka', 'attendance.device_log.time_basis.geo' => 'Asia/Dhaka', 'attendance.device_log.manual_sync_enabled' => true]);

        $run = $this->sync('2026-09-02', '2026-09-03');

        $this->assertSame(['read' => 3, 'imported' => 2, 'duplicate' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 1], $run->json('summary'));
        $event = AuditEvent::query()->where('company_id', $setup['own']->id)->where('subject_kind', DeviceSyncHistory::SUBJECT)->sole();
        $this->assertSame(DeviceSyncHistory::ACTION_COMPLETED, $event->action_kind);
        $this->assertSame('2026-09-02', $event->new_value['retry_from']);
        $this->assertSame(['read' => 3, 'imported' => 2, 'duplicate' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 1], $event->new_value['summary']);

        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertTrue($status->json('sync_enabled'));
        $this->assertSame('2026-09-03', $status->json('last_successful_sync.to'));
        $this->assertSame('2026-09-02', $status->json('suggested_range.from')); // the failed row is retried
        $this->assertSame('2026-09-03', $status->json('suggested_range.to'));

        // A repeat run stores nothing twice and keeps the unresolved retry point.
        $again = $this->sync('2026-09-02', '2026-09-03');
        $this->assertSame(['read' => 3, 'imported' => 0, 'duplicate' => 2, 'skipped' => 0, 'blocked' => 0, 'failed' => 1], $again->json('summary'));
        $this->assertSame(2, PunchEvent::query()->where('company_id', $setup['own']->id)->where('source_name', (string) config('attendance.device_log.source_name'))->count());
        $this->assertSame('2026-09-02', $this->getJson('/api/attendance/device-log/sync-status')->json('suggested_range.from'));
    }

    public function test_a_card_registered_after_a_run_brings_its_earlier_history_into_the_next_range(): void
    {
        $setup = $this->scenario();
        config(['attendance.device_log.time_basis.biometric' => 'Asia/Dhaka', 'attendance.device_log.time_basis.geo' => 'Asia/Dhaka', 'attendance.device_log.manual_sync_enabled' => true]);
        $this->sync('2026-09-02', '2026-09-03');
        Carbon::setTestNow(Carbon::parse('2026-09-03T12:05:00+06:00'));
        PunchIdentity::query()->create([
            'company_id' => $setup['own']->id,
            'employee_id' => $this->employee($setup['own'], 'SYN-LATE')->id,
            'identity_value' => 'CARD-3',
            'effective_from' => Carbon::parse('2026-08-25T00:00:00+06:00'),
        ]);

        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertSame('2026-08-25', $status->json('suggested_range.from'));

        $run = $this->sync('2026-08-25', '2026-09-03');
        $this->assertSame(1, $run->json('summary.imported')); // CARD-3 on 2026-09-01, never skipped by a cursor
        $this->assertSame(2, $run->json('summary.duplicate'));
    }

    public function test_a_source_connection_failure_is_reported_and_recorded_apart_from_relay_delay(): void
    {
        $setup = $this->scenario();
        config(['attendance.device_log.table' => 'missing_table']);

        $this->postJson('/api/attendance/device-log/import', [
            'from' => '2026-09-02', 'to' => '2026-09-02', 'confirm' => true, 'fingerprint' => str_repeat('a', 64),
        ])->assertStatus(503)->assertJsonPath('connectivity', 'failed');

        $this->assertSame(DeviceSyncHistory::ACTION_FAILED, AuditEvent::query()->where('company_id', $setup['own']->id)->where('subject_kind', DeviceSyncHistory::SUBJECT)->sole()->action_kind);
        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertSame('failed', $status->json('freshness.connectivity'));
        $this->assertNull($status->json('last_successful_sync'));
        $this->assertSame('device_import_failed', $status->json('last_attempt.action'));
    }

    public function test_history_and_imports_stay_inside_the_active_company(): void
    {
        $setup = $this->scenario();
        config(['attendance.device_log.time_basis.biometric' => 'Asia/Dhaka', 'attendance.device_log.time_basis.geo' => 'Asia/Dhaka', 'attendance.device_log.manual_sync_enabled' => true]);
        $this->sync('2026-09-02', '2026-09-03');
        $this->assertSame(0, PunchEvent::query()->where('company_id', $setup['other']->id)->count());

        $this->signInAsWriter($setup['other']);
        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertSame($setup['other']->company_name, $status->json('company_name'));
        $this->assertNull($status->json('last_successful_sync'));

        auth()->logout();
        $this->getJson('/api/attendance/device-log/sync-status')->assertUnauthorized();
    }

    private function sync(string $from, string $to): \Illuminate\Testing\TestResponse
    {
        $fingerprint = $this->postJson('/api/attendance/device-log/import', ['from' => $from, 'to' => $to])->assertOk()->json('fingerprint');

        return $this->postJson('/api/attendance/device-log/import', ['from' => $from, 'to' => $to, 'confirm' => true, 'fingerprint' => $fingerprint])->assertOk();
    }

    /**
     * @return array{own: Company, other: Company}
     */
    private function scenario(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'hrms-sync-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create the device log fixture.');
        }
        $this->fixturePath = $path;
        $connection = ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => false];
        config([
            'database.connections.device_log_fixture_setup' => $connection,
            'database.connections.device_log_fixture' => $connection,
            'attendance.device_log.connection' => 'device_log_fixture',
            'attendance.device_log.time_basis' => ['geo' => null, 'biometric' => null],
            'attendance.device_log.manual_sync_enabled' => false,
            'attendance.device_log.geo_company_aliases' => '',
            'attendance.device_log.geo_relay_times' => '10:00,18:00',
        ]);
        DB::purge('device_log_fixture_setup');
        DB::purge('device_log_fixture');
        Schema::connection('device_log_fixture_setup')->create('all_att_log', function ($table): void {
            $table->integer('id')->primary();
            $table->string('date');
            $table->string('emp_code');
            $table->integer('balid')->nullable();
            $table->string('company')->nullable();
            $table->string('area')->nullable();
            $table->string('location')->nullable();
        });
        DB::connection('device_log_fixture_setup')->table('all_att_log')->insert([
            ['id' => 1, 'date' => '2026-09-02 08:10:00', 'emp_code' => 'CARD-1', 'balid' => 9000001, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
            ['id' => 2, 'date' => '2026-09-02 17:30:00', 'emp_code' => 'CARD-1', 'balid' => 501, 'company' => 'synthetic', 'area' => null, 'location' => 'synthetic point'],
            ['id' => 3, 'date' => '2026-09-02 25:61:00', 'emp_code' => 'CARD-1', 'balid' => 9000002, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
            ['id' => 4, 'date' => '2026-09-01 09:00:00', 'emp_code' => 'CARD-3', 'balid' => 9000003, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
            ['id' => 5, 'date' => '2026-09-02 09:05:00', 'emp_code' => 'CARD-2', 'balid' => 9000004, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
        ]);

        // Cards exist before any run, as in production (registration time precedes the import).
        Carbon::setTestNow(Carbon::parse('2026-09-03T11:00:00+06:00'));
        $other = $this->company('Synthetic Sync Other');
        PunchIdentity::query()->create(['company_id' => $other->id, 'employee_id' => $this->employee($other, 'SYN-O1')->id, 'identity_value' => 'CARD-2', 'effective_from' => Carbon::parse('2026-01-01T00:00:00Z')]);
        $own = $this->company('Synthetic Sync Own');
        PunchIdentity::query()->create(['company_id' => $own->id, 'employee_id' => $this->employee($own, 'SYN-1')->id, 'identity_value' => 'CARD-1', 'effective_from' => Carbon::parse('2026-01-01T00:00:00Z')]);
        Carbon::setTestNow(Carbon::parse('2026-09-03T12:00:00+06:00'));
        config(['attendance.device_log.geo_company_aliases' => 'synthetic='.$own->id]); // ATT-SYNC-03
        $this->signInAsWriter($own);

        return ['own' => $own, 'other' => $other];
    }

    private function company(string $name): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        AttendancePolicy::query()->create(['company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last', 'correction_fields' => '']);

        return $company;
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]));
    }

    private function signInAsWriter(Company $company): void
    {
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
    }
}
