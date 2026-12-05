<?php

namespace Tests\Feature;

use App\Attendance\AttendanceLocks;
use App\Attendance\AttendanceSetupRegistry;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Punch\PunchIdentityRegistry;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * PROTECT-01A-FIX1a: punch recording, punch identity changes and attendance
 * setup take the same company-scoped period lock as finalization, shared and
 * last, so they never race with it and never block another company.
 */
class AttendanceInputLockTest extends EmployeeDatabaseTestCase
{
    public function test_punch_recording_takes_the_company_lock_last_and_still_accepts_finalized_periods(): void
    {
        $own = $this->company('Synthetic Lock Punch Own');
        $employee = $this->employee($own, 'LK-1');
        $key = AttendanceLocks::periodKey($own->id);

        $probe = $this->probe();
        try {
            $this->assertTrue($this->probeTry($probe, 'pg_try_advisory_xact_lock', $key), 'Nothing holds the period lock yet.');

            $seen = $this->recordSql(fn () => $this->punch($own, $employee, '2026-09-01T09:00:00+06:00'));

            $this->assertFalse($this->probeTry($probe, 'pg_try_advisory_xact_lock', $key), 'Finalization must wait for an in-flight punch.');
            $this->assertTrue($this->probeTry($probe, 'pg_try_advisory_xact_lock_shared', $key), 'Punch writers must not block each other.');
            $this->assertOrder($seen, [
                ['pg_advisory_xact_lock(', 'punch-card|SYN-LK-1'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['insert into "punch_events"', null],
            ]);

            // A finalized period does not refuse raw punches, and nothing is recalculated.
            AttendancePeriod::query()->create(['company_id' => $own->id, 'period_start' => '2026-09-02', 'period_end' => '2026-09-02', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
            $versions = AttendanceDayResultVersion::query()->where('company_id', $own->id)->count();
            $this->punch($own, $employee, '2026-09-02T09:00:00+06:00');
            $this->assertSame(2, PunchEvent::query()->where('company_id', $own->id)->count());
            $this->assertSame($versions, AttendanceDayResultVersion::query()->where('company_id', $own->id)->count());
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    public function test_an_in_flight_finalization_blocks_only_its_own_companys_punches(): void
    {
        $own = $this->company('Synthetic Lock Block Own');
        $ownEmployee = $this->employee($own, 'LK-2');
        $other = $this->company('Synthetic Lock Block Other');
        $otherEmployee = $this->employee($other, 'LK-3');

        $probe = $this->probe();
        $probe->beginTransaction();
        try {
            // The independent session holds the exclusive lock, as finalize() does for its company.
            $probe->select('select pg_advisory_xact_lock(hashtext(?)::bigint)', [AttendanceLocks::periodKey($own->id)]);
            DB::statement("SET LOCAL lock_timeout = '1s'");

            $this->punch($other, $otherEmployee, '2026-09-01T09:00:00+06:00');
            $this->assertSame(1, PunchEvent::query()->where('company_id', $other->id)->count(), 'Another company is not blocked.');

            $blocked = null;
            try {
                $this->punch($own, $ownEmployee, '2026-09-01T09:00:00+06:00');
            } catch (QueryException $exception) {
                $blocked = $exception->errorInfo[0] ?? null;
            }
            $this->assertSame('55P03', $blocked, 'The same company waits for the in-flight finalization.');
            $this->assertSame(0, PunchEvent::query()->where('company_id', $own->id)->count());
        } finally {
            $probe->rollBack();
            DB::statement('SET LOCAL lock_timeout = 0');
            DB::purge('pgsql_lock_probe');
        }

        // Once the finalization ends, the same punch is accepted.
        $this->punch($own, $ownEmployee, '2026-09-01T09:00:00+06:00');
        $this->assertSame(1, PunchEvent::query()->where('company_id', $own->id)->count());
    }

    public function test_punch_identity_registration_and_ending_take_the_company_lock_before_writing(): void
    {
        $company = $this->company('Synthetic Lock Identity');
        $employee = $this->employee($company, 'LK-4');
        $key = AttendanceLocks::periodKey($company->id);
        $registry = app(PunchIdentityRegistry::class);

        $probe = $this->probe();
        try {
            $registered = $this->recordSql(function () use ($registry, $company, $employee, &$identity): void {
                $identity = $registry->register($company->id, $employee->id, 'CARD-LK-4', '2026-09-01T00:00:00+06:00', null, 'Synthetic card');
            });
            $this->assertFalse($this->probeTry($probe, 'pg_try_advisory_xact_lock', $key));
            $this->assertOrder($registered, [
                ['pg_advisory_xact_lock(', 'punch-card|CARD-LK-4'],
                ['"punch_identities"', null, 'for update'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['insert into "punch_identities"', null],
            ]);

            $ended = $this->recordSql(fn () => $registry->end($company->id, $identity->id, '2026-09-30T00:00:00+06:00', 'Synthetic card returned'));
            $this->assertOrder($ended, [
                ['"punch_identities"', null, 'for update'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['update "punch_identities"', null],
            ]);
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    public function test_attendance_setup_takes_the_company_lock_after_its_row_lock_and_before_writing(): void
    {
        $company = $this->company('Synthetic Lock Setup');
        $employee = $this->employee($company, 'LK-5');
        $key = AttendanceLocks::periodKey($company->id);
        $setup = app(AttendanceSetupRegistry::class);
        $other = $this->company('Synthetic Lock Setup Other');
        $this->actingAsCompany($company);

        $probe = $this->probe();
        try {
            $created = $this->recordSql(function () use ($setup, $company, &$shift): void {
                $shift = $setup->createShift($company->id, 'Synthetic Lock Shift');
            });
            $this->assertFalse($this->probeTry($probe, 'pg_try_advisory_xact_lock', $key));
            $this->assertTrue($this->probeTry($probe, 'pg_try_advisory_xact_lock', AttendanceLocks::periodKey($other->id)), 'Another company is not locked.');
            $this->assertOrder($created, [
                ['"companies"', null, 'for update'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['insert into "shifts"', null],
            ]);

            $versioned = $this->recordSql(fn () => $setup->addShiftVersion($company->id, $shift->id, ['start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']));
            $this->assertOrder($versioned, [
                ['"shifts"', null, 'for update'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['"attendance_periods"', 'finalized'],
                ['insert into "shift_versions"', null],
            ]);

            $assigned = $this->recordSql(fn () => $setup->assignDefaultShift($company->id, $employee->id, $shift->id));
            $this->assertOrder($assigned, [
                ['"employees"', null, 'for update'],
                ['pg_advisory_xact_lock_shared(', $key],
                ['insert into "shift_assignment_candidates"', null],
            ]);
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    private function company(string $name): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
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

    private function actingAsCompany(Company $company): void
    {
        $this->signInFor($company, false);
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
            'source_name' => 'synthetic lock test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * A second, independent PostgreSQL session on the test database. It only issues
     * advisory lock calls, so it writes no rows.
     */
    private function probe(): Connection
    {
        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('pgsql_lock_probe');
        $this->assertSame('proedge_new_hrms_test', $probe->selectOne('select current_database() as name')->name);
        $this->assertNotSame(DB::selectOne('select pg_backend_pid() as pid')->pid, $probe->selectOne('select pg_backend_pid() as pid')->pid);

        return $probe;
    }

    private function probeTry(Connection $probe, string $function, string $key): bool
    {
        return (bool) $probe->selectOne('select '.$function.'(hashtext(?)::bigint) as acquired', [$key])->acquired;
    }

    /**
     * @return list<array{sql: string, bindings: array<int, mixed>}>
     */
    private function recordSql(callable $write): array
    {
        $seen = [];
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$seen, &$armed): void {
            if ($armed && $query->connectionName !== 'pgsql_lock_probe') {
                $seen[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
        try {
            $write();
        } finally {
            $armed = false;
        }

        return $seen;
    }

    /**
     * Each step is [sql fragment, binding that must be present or null, optional second sql fragment];
     * the steps must appear in this order.
     *
     * @param  list<array{sql: string, bindings: array<int, mixed>}>  $seen
     * @param  list<array{0: string, 1: ?string, 2?: string}>  $steps
     */
    private function assertOrder(array $seen, array $steps): void
    {
        $at = -1;
        foreach ($steps as $step) {
            $found = null;
            foreach ($seen as $index => $query) {
                if ($index <= $at || ! str_contains($query['sql'], $step[0])) {
                    continue;
                }
                if (isset($step[2]) && ! str_contains($query['sql'], $step[2])) {
                    continue;
                }
                if ($step[1] !== null && ! in_array($step[1], $query['bindings'], true)) {
                    continue;
                }
                $found = $index;
                break;
            }
            $this->assertNotNull($found, 'Expected, in order: '.$step[0].' '.($step[1] ?? ''));
            $at = $found;
        }
    }
}
