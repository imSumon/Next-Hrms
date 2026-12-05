<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Attendance\AttendanceEvaluationCache;
use App\Attendance\AttendanceFreshnessCheck;
use App\Attendance\AttendanceLocks;
use App\Attendance\AttendanceSetupRegistry;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PERF-1: the freshness check's request-local cache returns exactly what the
 * uncached evaluation returns, lives for one check only, keeps companies apart,
 * and never hides a committed policy change from the next check.
 */
class AttendanceEvaluationCacheTest extends EmployeeDatabaseTestCase
{
    public function test_a_saved_policy_change_is_read_by_the_next_check_without_any_cache_clearing(): void
    {
        $company = $this->company('Synthetic Cache Policy');
        $employee = $this->workingEmployee($company, 'CP-1');

        $policyReads = 0;
        $first = $this->countingPolicyReads($policyReads, fn () => $this->check($company));
        $this->assertSame([], $first['stale']);
        $this->assertSame(1, $policyReads, 'One check reads the policy once, so it cannot mix two policies.');
        $this->assertFalse(app()->bound(AttendanceEvaluationCache::class), 'The cache is discarded after the check.');

        app(AttendanceSetupRegistry::class)->savePolicy($company->id, $this->policyFields(['present_status_code' => 'PR']));

        $second = $this->check($company);
        $this->assertCount(1, $second['stale']);
        $this->assertSame([$employee->id, '2026-09-01'], [$second['stale'][0]['employee_id'], $second['stale'][0]['work_date']]);
        $this->assertContains('Status', $second['stale'][0]['changes']);
        $this->assertFalse(app()->bound(AttendanceEvaluationCache::class));
    }

    public function test_each_company_reads_its_own_policy(): void
    {
        $first = $this->company('Synthetic Cache Company A');
        $this->workingEmployee($first, 'CA-1');
        $second = $this->company('Synthetic Cache Company B');
        $this->workingEmployee($second, 'CB-1');

        app(AttendanceSetupRegistry::class)->savePolicy($first->id, $this->policyFields(['present_status_code' => 'PR']));

        $this->assertCount(1, $this->check($first)['stale']);
        $this->assertSame([], $this->check($second)['stale']);
        $this->assertCount(1, $this->check($first)['stale']);
        $this->assertSame('P', AttendancePolicy::query()->where('company_id', $second->id)->value('present_status_code'));
    }

    public function test_a_policy_update_waits_for_an_in_flight_finalization_and_finalization_waits_for_it(): void
    {
        $company = $this->company('Synthetic Cache Policy Lock');
        $key = AttendanceLocks::periodKey($company->id);
        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('pgsql_lock_probe');
        try {
            $this->assertSame('proedge_new_hrms_test', $probe->selectOne('select current_database() as name')->name);
            $this->assertNotSame(DB::selectOne('select pg_backend_pid() as pid')->pid, $probe->selectOne('select pg_backend_pid() as pid')->pid);

            // The independent session holds the exclusive lock, as finalize() does while it checks.
            $probe->beginTransaction();
            $probe->select('select pg_advisory_xact_lock(hashtext(?)::bigint)', [$key]);
            DB::statement("SET LOCAL lock_timeout = '1s'");
            $state = null;
            try {
                app(AttendanceSetupRegistry::class)->savePolicy($company->id, $this->policyFields(['present_status_code' => 'PR']));
            } catch (QueryException $exception) {
                $state = $exception->errorInfo[0] ?? null;
            }
            $this->assertSame('55P03', $state, 'The policy writer waits for the finalization.');
            $this->assertSame('P', AttendancePolicy::query()->where('company_id', $company->id)->value('present_status_code'));
            $probe->rollBack();
            DB::statement('SET LOCAL lock_timeout = 0');

            // Once it ends, the update goes through and holds the shared lock until its transaction ends.
            app(AttendanceSetupRegistry::class)->savePolicy($company->id, $this->policyFields(['present_status_code' => 'PR']));
            $this->assertSame('PR', AttendancePolicy::query()->where('company_id', $company->id)->value('present_status_code'));
            $this->assertFalse((bool) $probe->selectOne('select pg_try_advisory_xact_lock(hashtext(?)::bigint) as acquired', [$key])->acquired, 'Finalization waits for the policy update.');
        } finally {
            if ($probe->transactionLevel() > 0) {
                $probe->rollBack();
            }
            DB::purge('pgsql_lock_probe');
        }
    }

    public function test_cached_and_uncached_evaluations_are_identical_and_later_changes_are_detected(): void
    {
        $company = $this->company('Synthetic Cache Equivalence', ['shift_winner' => 'hybrid']);
        DB::table('attendance_weekly_off_rules')->insert(['id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id, 'weekday' => Carbon::FRIDAY, 'effective_from' => '2026-01-01', 'effective_to' => null, 'created_at' => now(), 'updated_at' => now()]);
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-09-08', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);

        // Day shift whose version changes on 10 September.
        $day = Shift::query()->create(['company_id' => $company->id, 'name' => 'Synthetic day']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $day->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01', 'effective_to' => '2026-09-09']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $day->id, 'start_time' => '08:30', 'end_time' => '17:30', 'crosses_midnight' => false, 'effective_from' => '2026-09-10']);
        $late = $this->shift($company, 'Synthetic late', '11:00', '20:00', false);
        $night = $this->shift($company, 'Synthetic night', '20:00', '05:00', true, 60, 60);
        $longNight = $this->shift($company, 'Synthetic long night', '20:00', '05:00', true, 60, 300);
        $earlyDay = $this->shift($company, 'Synthetic early day', '08:00', '17:00', false, 120, null);

        // E1: default day shift, dated assignment to the late shift from 11 to 14 September.
        $mid = $this->employee($company, 'CE-1');
        $this->assign($company, $mid, $day);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $mid->id, 'shift_id' => $late->id, 'candidate_kind' => 'default', 'effective_from' => '2026-09-11', 'effective_to' => '2026-09-14']);
        // E2: overnight shift with punch margins.
        $overnight = $this->employee($company, 'CE-2');
        $this->assign($company, $overnight, $night);
        // E3: published and draft roster entries, and a published roster day off.
        $rostered = $this->employee($company, 'CE-3');
        $this->assign($company, $rostered, $day);
        $this->roster($company, $rostered, $late, '2026-09-05', 'published');
        $this->roster($company, $rostered, $late, '2026-09-06', 'draft');
        $this->roster($company, $rostered, $day, '2026-09-09', 'published', 'off');
        // E4: a night shift ending 10:00 with its margin, then a rostered early day starting 06:00 with
        // its margin; a punch at 07:00 on the 4th falls in both windows and is ambiguous.
        $ambiguous = $this->employee($company, 'CE-4');
        $this->assign($company, $ambiguous, $longNight);
        $this->roster($company, $ambiguous, $earlyDay, '2026-09-04', 'published');

        for ($d = 1; $d <= 14; $d++) {
            $date = sprintf('2026-09-%02d', $d);
            $this->punch($company, $mid, $date.'T09:00:00+06:00');
            $this->punch($company, $mid, $date.'T18:00:00+06:00');
            $this->punch($company, $rostered, $date.'T09:05:00+06:00');
            $this->punch($company, $rostered, $date.'T18:10:00+06:00');
            $this->punch($company, $overnight, $date.'T20:05:00+06:00');
            $this->punch($company, $overnight, Carbon::parse($date)->addDay()->toDateString().'T04:55:00+06:00');
        }
        $this->punch($company, $ambiguous, '2026-09-04T07:00:00+06:00');

        $employees = [$mid->id, $overnight->id, $rostered->id, $ambiguous->id];
        $uncachedQueries = 0;
        $cachedQueries = 0;
        $uncached = $this->countingQueries($uncachedQueries, fn () => $this->outcomes($company, $employees, false));
        $cached = $this->countingQueries($cachedQueries, fn () => $this->outcomes($company, $employees, true));
        $this->assertSame($uncached, $cached, 'The cache must not change any evaluation, including errors.');
        $this->assertLessThan($uncachedQueries, $cachedQueries);
        $this->assertArrayHasKey('error', $uncached[$ambiguous->id.'|2026-09-03'], 'The neighbouring-day ambiguity check still runs.');
        $this->assertSame($this->versionId($late), $uncached[$rostered->id.'|2026-09-05']['shift_version_id'], 'A published roster wins.');
        $this->assertSame($this->versionId($day), $uncached[$rostered->id.'|2026-09-06']['shift_version_id'], 'A draft roster is ignored.');
        $this->assertSame($this->versionId($late), $uncached[$mid->id.'|2026-09-12']['shift_version_id'], 'A dated assignment applies mid-month.');
        $this->assertNotSame($uncached[$mid->id.'|2026-09-09']['shift_version_id'], $uncached[$mid->id.'|2026-09-10']['shift_version_id'], 'A new shift version applies from its date.');
        $this->assertFalse(app()->bound(AttendanceEvaluationCache::class));

        // Calculate every evaluable day, then check: nothing stale and nothing written.
        foreach ([$mid, $overnight, $rostered] as $employee) {
            for ($d = 1; $d <= 14; $d++) {
                $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => sprintf('2026-09-%02d', $d)])->assertCreated();
            }
        }
        $writes = [];
        $watching = false;
        DB::listen(function (QueryExecuted $query) use (&$writes, &$watching): void {
            if ($watching && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });
        $watching = true;
        $clean = $this->check($company);
        $watching = false;
        $this->assertSame([[], [], []], [$clean['stale'], $clean['unevaluable'], $clean['correction_conflicts']]);
        $this->assertSame([], $writes, 'The freshness check writes nothing.');

        // Later inputs: a delayed punch, a newly published roster entry and a new holiday.
        $this->punch($company, $mid, '2026-09-03T23:00:00+06:00');
        $this->roster($company, $mid, $day, '2026-09-13', 'published');
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic late holiday']);
        $watching = true;
        $stale = collect($this->check($company)['stale'])->keyBy(fn (array $row): string => $row['employee_id'].'|'.$row['work_date']);
        $watching = false;
        $this->assertContains('Selected punches', $stale[$mid->id.'|2026-09-03']['changes']);
        $this->assertContains('Shift', $stale[$mid->id.'|2026-09-13']['changes']);
        $this->assertContains('Day type', $stale[$rostered->id.'|2026-09-02']['changes']);
        $this->assertSame($stale->keys()->all(), $stale->sortBy(fn (array $row): string => $row['work_date'].'|'.$row['employee_id'])->keys()->all(), 'Results keep date-then-employee order.');
        $this->assertSame([], $writes);
    }

    public function test_the_cache_lives_for_one_invocation_and_restores_an_outer_one(): void
    {
        $company = $this->company('Synthetic Cache Lifetime');
        $this->workingEmployee($company, 'CL-1');

        $outer = new AttendanceEvaluationCache;
        $outer->run(function (AttendanceEvaluationCache $cache) use ($company): void {
            $cache->remember('marker', fn (): int => 1);
            $this->check($company);
            $this->assertSame($cache, AttendanceEvaluationCache::active(), 'The outer cache is restored after a nested check.');
            $this->assertSame(1, $cache->count(), 'The nested check used its own cache.');
        });
        $this->assertFalse(app()->bound(AttendanceEvaluationCache::class));

        try {
            (new AttendanceEvaluationCache)->run(function (): void {
                throw new \RuntimeException('Synthetic failure');
            });
        } catch (\RuntimeException) {
        }
        $this->assertFalse(app()->bound(AttendanceEvaluationCache::class), 'An exception leaves no cache behind.');
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function company(string $name, array $policy = []): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::FINALIZE_PERIOD, 'authorized_at' => now()]);
        AttendancePolicy::query()->create(array_merge([
            'company_id' => $company->id,
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'correction_fields' => '',
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
        ], $this->policyFields(), $policy));

        return $company;
    }

    /**
     * Every setup-managed policy field, as AttendanceSetupRegistry::savePolicy() replaces them all.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function policyFields(array $overrides = []): array
    {
        return array_merge([
            'timezone' => 'Asia/Dhaka',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => null,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'holiday_status_code' => 'H',
            'holiday_attended_status_code' => 'HW',
        ], $overrides);
    }

    private function workingEmployee(Company $company, string $code): Employee
    {
        $employee = $this->employee($company, $code);
        $this->assign($company, $employee, $this->shift($company, 'Synthetic '.$code, '09:00', '18:00', false));
        $this->punch($company, $employee, '2026-09-01T09:00:00+06:00');
        $this->punch($company, $employee, '2026-09-01T18:00:00+06:00');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-01'])->assertCreated();

        return $employee;
    }

    private function shift(Company $company, string $name, string $start, string $end, bool $crosses, ?int $before = null, ?int $after = null): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01', 'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after]);

        return $shift;
    }

    private function versionId(Shift $shift): string
    {
        return (string) ShiftVersion::query()->where('shift_id', $shift->id)->orderBy('effective_from')->value('id');
    }

    private function assign(Company $company, Employee $employee, Shift $shift): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
    }

    private function roster(Company $company, Employee $employee, Shift $shift, string $date, string $state, string $kind = 'shift'): void
    {
        ShiftAssignmentCandidate::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'shift_id' => $kind === 'off' ? null : $shift->id,
            'candidate_kind' => 'roster',
            'roster_work_date' => $date,
            'roster_entry_kind' => $kind,
            'roster_state' => $state,
            'published_by_user_id' => $state === 'published' ? auth()->id() : null,
            'published_at' => $state === 'published' ? now() : null,
        ]);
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
            'source_name' => 'synthetic cache test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(Company $company): array
    {
        return app(AttendanceFreshnessCheck::class)->check($company->id, '2026-09-01', '2026-09-30');
    }

    /**
     * Every employee-day's evaluation, or its validation errors, in the check's employee-then-date order.
     *
     * @param  list<string>  $employees
     * @return array<string, mixed>
     */
    private function outcomes(Company $company, array $employees, bool $cached): array
    {
        $collect = function () use ($company, $employees): array {
            $processor = app(AttendanceDayProcessor::class);
            $out = [];
            foreach ($employees as $employeeId) {
                for ($d = 1; $d <= 14; $d++) {
                    $date = sprintf('2026-09-%02d', $d);
                    try {
                        $out[$employeeId.'|'.$date] = $processor->preview($company->id, $employeeId, $date);
                    } catch (ValidationException $exception) {
                        $out[$employeeId.'|'.$date] = ['error' => $exception->errors()];
                    }
                }
            }

            return $out;
        };

        return $cached ? (new AttendanceEvaluationCache)->run(fn (): array => $collect()) : $collect();
    }

    private function countingQueries(int &$count, callable $work): mixed
    {
        $armed = true;
        DB::listen(function () use (&$count, &$armed): void {
            if ($armed) {
                $count++;
            }
        });
        try {
            return $work();
        } finally {
            $armed = false;
        }
    }

    private function countingPolicyReads(int &$count, callable $work): mixed
    {
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$count, &$armed): void {
            if ($armed && str_contains($query->sql, 'from "attendance_policies"')) {
                $count++;
            }
        });
        try {
            return $work();
        } finally {
            $armed = false;
        }
    }
}
