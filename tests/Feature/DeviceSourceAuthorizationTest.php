<?php

namespace Tests\Feature;

use App\Attendance\DeviceSourceAuthorization;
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
 * ATT-SYNC-03: source-specific import authorization. GEO, biometric and unknown rows are told
 * apart; each kind needs its own approved time basis; GEO rows must carry the alias of the
 * company holding the card; classification and bases are bound to the preview fingerprint.
 * Synthetic data only.
 */
class DeviceSourceAuthorizationTest extends EmployeeDatabaseTestCase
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

    public function test_rows_are_classified_by_relay_and_all_stay_blocked_without_approval(): void
    {
        $this->scenario();

        $preview = $this->preview('2026-12-05', '2026-12-05');
        $rows = collect($preview->json('rows'))->keyBy('source_event_id');

        $this->assertSame('geo', $rows['all_att_log:1']['source_kind']);
        $this->assertSame('synthgeo', $rows['all_att_log:1']['source_company_alias']);
        $this->assertSame('biometric', $rows['all_att_log:2']['source_kind']);
        $this->assertSame('unknown', $rows['all_att_log:3']['source_kind']); // no balid
        $this->assertSame('unknown', $rows['all_att_log:4']['source_kind']); // company without location
        $this->assertSame('time_basis_unapproved', $rows['all_att_log:1']['outcome']);
        $this->assertSame('time_basis_unapproved', $rows['all_att_log:2']['outcome']);
        $this->assertSame('unknown_source', $rows['all_att_log:3']['outcome']);
        $this->assertSame('unknown_source', $rows['all_att_log:4']['outcome']);
        $this->assertSame(['geo' => null, 'biometric' => null], $preview->json('time_bases'));
        $this->assertArrayNotHasKey('location', $rows['all_att_log:1']); // the location itself is never read

        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertFalse($status->json('time_basis_approved'));
        $this->assertFalse($status->json('sync_enabled'));
        $this->assertSame(0, PunchEvent::query()->count() - $this->baselinePunches);
    }

    public function test_geo_only_approval_imports_geo_unchanged_and_keeps_biometric_and_unknown_blocked(): void
    {
        Http::preventStrayRequests();
        $setup = $this->scenario();
        config(['attendance.device_log.time_basis.geo' => 'Asia/Dhaka']);

        $run = $this->sync('2026-12-05', '2026-12-05');
        $rows = collect($run->json('rows'))->keyBy('source_event_id');

        $this->assertSame('recorded', $rows['all_att_log:1']['outcome']);
        $this->assertSame('2026-12-05 15:42:54', $rows['all_att_log:1']['source_wall_time']);
        $this->assertSame('2026-12-05T15:42:54+06:00', $rows['all_att_log:1']['event_at']); // wall time unchanged
        $this->assertSame('time_basis_unapproved', $rows['all_att_log:2']['outcome']);
        $this->assertSame('unknown_source', $rows['all_att_log:3']['outcome']);
        $this->assertSame(['read' => 4, 'imported' => 1, 'duplicate' => 0, 'skipped' => 0, 'blocked' => 3, 'failed' => 0], $run->json('summary'));

        $event = PunchEvent::query()->where('company_id', $setup['own']->id)->sole();
        $this->assertSame('all_att_log:1', $event->source_event_id);
        $this->assertSame('2026-12-05T09:42:54+00:00', Carbon::parse($event->event_at)->utc()->toIso8601String());

        // History keeps the bases and the blocked rows open for a later run (no skipping cursor).
        $audit = AuditEvent::query()->where('company_id', $setup['own']->id)->where('subject_kind', DeviceSyncHistory::SUBJECT)->sole();
        $this->assertSame(['geo' => 'Asia/Dhaka', 'biometric' => null], $audit->new_value['time_bases']);
        $this->assertSame('2026-12-05', $audit->new_value['retry_from']);
        $this->assertSame(['time_basis_unapproved' => 1], $audit->new_value['by_kind']['biometric']);

        // Sync now stays off until manual sync is separately enabled.
        $status = $this->getJson('/api/attendance/device-log/sync-status')->assertOk();
        $this->assertTrue($status->json('time_basis_approved'));
        $this->assertFalse($status->json('sync_enabled'));
        $this->assertStringContainsString('Manual synchronization is not enabled', (string) $status->json('sync_blocked_reason'));

        // Approving biometric later brings its row in; the GEO row is an idempotent duplicate.
        config(['attendance.device_log.time_basis.biometric' => 'Asia/Dhaka']);
        $later = $this->sync('2026-12-05', '2026-12-05');
        $this->assertSame(['read' => 4, 'imported' => 1, 'duplicate' => 1, 'skipped' => 0, 'blocked' => 2, 'failed' => 0], $later->json('summary'));
    }

    public function test_a_geo_alias_that_does_not_belong_to_the_card_company_is_blocked(): void
    {
        $setup = $this->scenario();
        config([
            'attendance.device_log.time_basis.geo' => 'Asia/Dhaka',
            'attendance.device_log.geo_company_aliases' => 'synthgeo='.$setup['other']->id,
        ]);

        $rows = collect($this->preview('2026-12-05', '2026-12-05')->json('rows'))->keyBy('source_event_id');
        $this->assertSame('geo_company_mismatch', $rows['all_att_log:1']['outcome']);

        config(['attendance.device_log.geo_company_aliases' => '']); // an unmapped alias is a mismatch too
        $rows = collect($this->preview('2026-12-05', '2026-12-05')->json('rows'))->keyBy('source_event_id');
        $this->assertSame('geo_company_mismatch', $rows['all_att_log:1']['outcome']);
        $this->assertSame(0, PunchEvent::query()->where('company_id', $setup['own']->id)->count());
    }

    public function test_the_fingerprint_binds_the_time_bases_and_the_classification(): void
    {
        $setup = $this->scenario();
        $unapproved = $this->preview('2026-12-05', '2026-12-05')->json('fingerprint');
        config(['attendance.device_log.time_basis.geo' => 'Asia/Dhaka']);
        $approved = $this->preview('2026-12-05', '2026-12-05')->json('fingerprint');
        $this->assertNotSame($unapproved, $approved);

        // A fingerprint previewed before the approval cannot confirm an import after it.
        $this->confirm('2026-12-05', '2026-12-05', $unapproved)->assertUnprocessable()->assertJsonValidationErrors(['fingerprint']);

        // A row whose classification changes after the preview invalidates the fingerprint.
        DB::connection('device_log_fixture_setup')->table('all_att_log')->where('id', 1)->update(['location' => null]);
        $this->confirm('2026-12-05', '2026-12-05', $approved)->assertUnprocessable()->assertJsonValidationErrors(['fingerprint']);
        $this->assertSame(0, PunchEvent::query()->where('company_id', $setup['own']->id)->count());
    }

    public function test_a_controlled_run_is_limited_to_the_listed_rows_and_keeps_its_range_open(): void
    {
        $setup = $this->scenario();
        config(['attendance.device_log.time_basis.geo' => 'Asia/Dhaka']);
        DB::connection('device_log_fixture_setup')->table('all_att_log')->insert([
            ['id' => 5, 'date' => '2026-12-05 17:58:00', 'emp_code' => 'GEO-CARD', 'balid' => 43300, 'company' => 'synthgeo', 'area' => null, 'location' => 'synthetic point'],
        ]);
        $only = ['all_att_log:1'];

        $fingerprint = $this->postJson('/api/attendance/device-log/import', ['from' => '2026-12-05', 'to' => '2026-12-05', 'source_event_ids' => $only])
            ->assertOk()->assertJsonCount(1, 'rows')->json('fingerprint');
        // The narrowing is part of the fingerprint: the same fingerprint cannot confirm the whole range.
        $this->confirm('2026-12-05', '2026-12-05', $fingerprint)->assertUnprocessable();
        $run = $this->postJson('/api/attendance/device-log/import', ['from' => '2026-12-05', 'to' => '2026-12-05', 'source_event_ids' => $only, 'confirm' => true, 'fingerprint' => $fingerprint])->assertOk();

        $this->assertSame(1, $run->json('summary.imported'));
        $this->assertSame(['all_att_log:1'], PunchEvent::query()->where('company_id', $setup['own']->id)->pluck('source_event_id')->all());
        $audit = AuditEvent::query()->where('company_id', $setup['own']->id)->where('subject_kind', DeviceSyncHistory::SUBJECT)->sole();
        $this->assertSame($only, $audit->new_value['source_event_ids']);
        $this->assertSame('2026-12-05', $audit->new_value['retry_from']); // the unlisted row 5 is not skipped later

        $this->postJson('/api/attendance/device-log/import', ['from' => '2026-12-05', 'to' => '2026-12-05', 'source_event_ids' => ['all_att_log:01']])
            ->assertUnprocessable()->assertJsonValidationErrors(['source_event_ids.0']);
    }

    public function test_classification_rules(): void
    {
        $this->assertSame(DeviceSourceAuthorization::GEO, DeviceSourceAuthorization::classify(['company' => 'x', 'has_location' => true, 'balid' => '1', 'area' => null]));
        $this->assertSame(DeviceSourceAuthorization::BIOMETRIC, DeviceSourceAuthorization::classify(['company' => '', 'has_location' => false, 'balid' => '1', 'area' => 'Gate']));
        $this->assertSame(DeviceSourceAuthorization::UNKNOWN, DeviceSourceAuthorization::classify(['company' => null, 'has_location' => true, 'balid' => '1', 'area' => 'Gate']));
        $this->assertSame(DeviceSourceAuthorization::UNKNOWN, DeviceSourceAuthorization::classify(['company' => null, 'has_location' => false, 'balid' => '1', 'area' => '']));
        $this->assertSame(DeviceSourceAuthorization::UNKNOWN, DeviceSourceAuthorization::classify(['company' => 'x', 'has_location' => true, 'balid' => null, 'area' => null]));
        config(['attendance.device_log.time_basis.geo' => 'Not/AZone']);
        $this->assertNull(app(DeviceSourceAuthorization::class)->basis(DeviceSourceAuthorization::GEO)); // invalid zone authorizes nothing
        $this->assertNull(app(DeviceSourceAuthorization::class)->basis(DeviceSourceAuthorization::UNKNOWN));
    }

    private int $baselinePunches = 0;

    private function preview(string $from, string $to): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/device-log/import', ['from' => $from, 'to' => $to])->assertOk();
    }

    private function confirm(string $from, string $to, string $fingerprint): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/device-log/import', ['from' => $from, 'to' => $to, 'confirm' => true, 'fingerprint' => $fingerprint]);
    }

    private function sync(string $from, string $to): \Illuminate\Testing\TestResponse
    {
        return $this->confirm($from, $to, $this->preview($from, $to)->json('fingerprint'))->assertOk();
    }

    /**
     * @return array{own: Company, other: Company}
     */
    private function scenario(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'hrms-src-');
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
            ['id' => 1, 'date' => '2026-12-05 15:42:54', 'emp_code' => 'GEO-CARD', 'balid' => 43257, 'company' => 'synthgeo', 'area' => null, 'location' => 'synthetic point'],
            ['id' => 2, 'date' => '2026-12-05 09:01:00', 'emp_code' => 'GEO-CARD', 'balid' => 9100001, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
            ['id' => 3, 'date' => '2026-12-05 10:00:00', 'emp_code' => 'GEO-CARD', 'balid' => null, 'company' => null, 'area' => 'Synthetic gate', 'location' => null],
            ['id' => 4, 'date' => '2026-12-05 11:00:00', 'emp_code' => 'GEO-CARD', 'balid' => 43258, 'company' => 'synthgeo', 'area' => null, 'location' => null],
            ['id' => 6, 'date' => '2026-12-05 12:00:00', 'emp_code' => 'OTHER-CARD', 'balid' => 43259, 'company' => 'synthother', 'area' => null, 'location' => 'synthetic point'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-05T18:00:00+06:00'));
        $other = $this->company('Synthetic Source Other');
        PunchIdentity::query()->create(['company_id' => $other->id, 'employee_id' => $this->employee($other, 'SYN-O1')->id, 'identity_value' => 'OTHER-CARD', 'effective_from' => Carbon::parse('2026-11-01T00:00:00+06:00')]);
        $own = $this->company('Synthetic Source Own');
        PunchIdentity::query()->create(['company_id' => $own->id, 'employee_id' => $this->employee($own, 'SYN-GEO')->id, 'identity_value' => 'GEO-CARD', 'effective_from' => Carbon::parse('2026-11-01T00:00:00+06:00')]);
        config(['attendance.device_log.geo_company_aliases' => 'synthgeo='.$own->id.',synthother='.$other->id]);
        Carbon::setTestNow(Carbon::parse('2026-12-05T18:10:00+06:00'));
        $this->signInAsWriter($own);
        $this->baselinePunches = PunchEvent::query()->count();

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
