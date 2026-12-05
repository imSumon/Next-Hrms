<?php

namespace Tests\Performance;

use App\Attendance\AttendanceDayProcessor;
use App\Attendance\AttendanceFreshnessCheck;
use App\Attendance\AttendancePeriodReport;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\EmployeeDatabaseTestCase;

/**
 * P1-ATT-PROTECT-BENCH-0: baseline cost of the finalize freshness check and the
 * period report on synthetic garments data. Measurement only.
 *
 * Safety: PostgreSQL proedge_new_hrms_test only (verified before any insert),
 * one synthetic company per dataset, every row rolled back by DatabaseTransactions,
 * no period is opened, finalized or reopened. Not part of the Unit or Feature suites.
 */
#[Group('benchmark')]
class AttendanceFreshnessBenchmarkTest extends EmployeeDatabaseTestCase
{
    private const FROM = '2026-09-01';

    private const TO = '2026-09-30';

    private const HOLIDAY = '2026-09-16';

    private const CHECK_LIMIT_SECONDS = 300;

    /** Keeps the whole supervised run inside the 10-minute foreground limit. */
    private const RUN_BUDGET_SECONDS = 520;

    private static ?array $datasetA = null;

    private static int $queries = 0;

    private static bool $counting = false;

    public function test_dataset_a_200_employees_by_30_days(): void
    {
        self::$datasetA = $this->runDataset('A', 200);
        $this->assertSame(0, self::$datasetA['sanity']['stale'] + self::$datasetA['sanity']['unevaluable']);
    }

    public function test_dataset_b_500_employees_by_30_days(): void
    {
        $a = self::$datasetA;
        if ($a === null || ($a['sanity']['stale'] + $a['sanity']['unevaluable']) !== 0) {
            $this->writeResult('B', ['skipped' => 'Dataset A did not complete with a clean sanity check.']);
            $this->markTestSkipped('Dataset A did not complete cleanly.');
        }
        if ($a['check_seconds'] > self::CHECK_LIMIT_SECONDS) {
            $this->writeResult('B', ['skipped' => 'Dataset A freshness check exceeded '.self::CHECK_LIMIT_SECONDS.' s.']);
            $this->markTestSkipped('Dataset A freshness check exceeded the limit.');
        }
        $projected = $a['total_seconds'] * 2.5;
        if ($a['total_seconds'] + $projected > self::RUN_BUDGET_SECONDS) {
            $this->writeResult('B', ['skipped' => sprintf('Projected dataset B time %.0f s would exceed the %d s supervised run budget.', $projected, self::RUN_BUDGET_SECONDS)]);
            $this->markTestSkipped('Dataset B would exceed the supervised run budget.');
        }

        $b = $this->runDataset('B', 500);
        $this->assertSame(0, $b['sanity']['stale'] + $b['sanity']['unevaluable']);
    }

    /**
     * @return array<string, mixed>
     */
    private function runDataset(string $label, int $employees): array
    {
        $start = hrtime(true);
        $this->assertIsolated();
        $this->listen();

        $setupStart = hrtime(true);
        [$company, $rows] = $this->seedDataset($label, $employees);
        $setupSeconds = $this->seconds($setupStart);

        $check = app(AttendanceFreshnessCheck::class);
        $sanity = $check->check($company->id, self::FROM, self::TO);
        $sanityCounts = ['stale' => count($sanity['stale']), 'unevaluable' => count($sanity['unevaluable']), 'correction_conflicts' => count($sanity['correction_conflicts'])];

        // Pass 1: freshness check with query counting.
        [$checkQueries] = $this->measure(fn () => $check->check($company->id, self::FROM, self::TO), true);
        // Pass 2: freshness check timed without counting.
        [, $checkSeconds, $checkMemory] = $this->measure(fn () => $check->check($company->id, self::FROM, self::TO), false);
        // Pass 3: period report, as finalize builds it before the check.
        [$reportQueries, $reportSeconds, $reportMemory] = $this->measure(fn () => app(AttendancePeriodReport::class)->build($company->id, self::FROM, self::TO), true);

        $days = $rows['attendance_day_results'];
        $scale = 90000 / $days;
        $result = [
            'employees' => $employees,
            'employee_days' => $days,
            'rows' => $rows,
            'setup_seconds' => round($setupSeconds, 2),
            'sanity' => $sanityCounts,
            'check_queries' => $checkQueries,
            'check_queries_per_day' => round($checkQueries / $days, 2),
            'check_seconds' => round($checkSeconds, 2),
            'check_ms_per_day' => round($checkSeconds * 1000 / $days, 3),
            'check_peak_memory_mb' => round($checkMemory / 1048576, 1),
            'report_queries' => $reportQueries,
            'report_seconds' => round($reportSeconds, 2),
            'report_peak_memory_mb' => round($reportMemory / 1048576, 1),
            'estimated_finalize_lock_seconds' => round($checkSeconds + $reportSeconds, 2),
            'projection_3000x30' => [
                'check_queries' => (int) round($checkQueries * $scale),
                'check_seconds' => round($checkSeconds * $scale, 1),
                'report_seconds' => round($reportSeconds * $scale, 1),
                'finalize_lock_seconds' => round(($checkSeconds + $reportSeconds) * $scale, 1),
                'note' => 'Linear scale-up; memory is not projected linearly.',
            ],
            'database' => DB::selectOne('select current_database() as name')->name,
            'postgres' => DB::selectOne('show server_version')->server_version,
            'php_memory_limit' => ini_get('memory_limit'),
        ];
        $result['total_seconds'] = round($this->seconds($start), 2);
        $this->writeResult($label, $result);

        return $result;
    }

    private function assertIsolated(): void
    {
        $this->assertSame('pgsql', DB::connection()->getName());
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as name')->name);
        // DatabaseTransactions has opened the rollback transaction before the test body runs.
        $this->assertGreaterThanOrEqual(1, DB::transactionLevel());
    }

    /**
     * @return array{0: Company, 1: array<string, int>}
     */
    private function seedDataset(string $label, int $count): array
    {
        mt_srand($count);
        $company = Company::query()->create(['company_name' => 'BENCH-0 Synthetic Garments '.$label.' '.Str::ulid(), 'status' => 'Active']);
        $user = $this->signInFor($company, false);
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
            'non_working_status_code' => 'O',
            'non_working_attended_status_code' => 'OW',
            'holiday_status_code' => 'H',
            'holiday_attended_status_code' => 'HW',
        ]);
        $day = Shift::query()->create(['company_id' => $company->id, 'name' => 'Bench Day']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $day->id, 'start_time' => '08:00', 'end_time' => '17:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
        $night = Shift::query()->create(['company_id' => $company->id, 'name' => 'Bench Night']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $night->id, 'start_time' => '20:00', 'end_time' => '05:00', 'crosses_midnight' => true, 'effective_from' => '2026-01-01']);
        DB::table('attendance_weekly_off_rules')->insert(['id' => $this->id(), 'company_id' => $company->id, 'weekday' => Carbon::FRIDAY, 'effective_from' => '2026-01-01', 'effective_to' => null, 'created_at' => now(), 'updated_at' => now()]);
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => self::HOLIDAY, 'day_kind' => 'holiday', 'name' => 'Bench holiday']);

        $zone = new \DateTimeZone('Asia/Dhaka');
        // Explicit offsets so timestamptz values never depend on the session time zone.
        $now = now()->utc()->format('Y-m-d H:i:sP');
        $employees = [];
        $identities = [];
        $events = [];
        for ($i = 1; $i <= $count; $i++) {
            $isNight = $i % 5 === 0;
            $employee = $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => sprintf('B0-%s-%04d', $label, $i), 'display_name' => 'Bench Worker '.$i]));
            ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $isNight ? $night->id : $day->id, 'candidate_kind' => 'default']);
            $identityId = $this->id();
            $identities[] = ['id' => $identityId, 'company_id' => $company->id, 'employee_id' => $employee->id, 'identity_value' => $employee->employee_code, 'effective_from' => '2026-01-01 00:00:00+00', 'effective_to' => null, 'created_at' => $now];
            $employees[] = $employee->id;

            for ($date = Carbon::parse(self::FROM); $date->lessThanOrEqualTo(Carbon::parse(self::TO)); $date->addDay()) {
                $off = $date->dayOfWeek === Carbon::FRIDAY || $date->toDateString() === self::HOLIDAY;
                $roll = mt_rand(1, 100);
                [$in, $out] = $off ? [$roll <= 2, $roll <= 2] : [$roll <= 95, $roll <= 90];
                $base = Carbon::parse($date->toDateString().($isNight ? ' 20:00:00' : ' 08:00:00'), $zone);
                if ($in) {
                    $events[] = $this->event($company->id, $identityId, $user->id, $base->copy()->addMinutes(mt_rand($isNight ? 0 : -10, $isNight ? 15 : 10)), $now);
                }
                if ($out) {
                    $events[] = $this->event($company->id, $identityId, $user->id, $base->copy()->addHours(9)->addMinutes(mt_rand($isNight ? -15 : 0, $isNight ? 0 : 20)), $now);
                }
            }
        }
        foreach (array_chunk($identities, 500) as $chunk) {
            DB::table('punch_identities')->insert($chunk);
        }
        foreach (array_chunk($events, 500) as $chunk) {
            DB::table('punch_events')->insert($chunk);
        }

        // Result versions carry exactly what the calculation would store, from its own read-only evaluation.
        $processor = app(AttendanceDayProcessor::class);
        $versions = [];
        $results = [];
        foreach ($employees as $employeeId) {
            for ($date = Carbon::parse(self::FROM); $date->lessThanOrEqualTo(Carbon::parse(self::TO)); $date->addDay()) {
                $values = $processor->preview($company->id, $employeeId, $date->toDateString());
                $versionId = $this->id();
                $versions[] = $values + [
                    'id' => $versionId,
                    'company_id' => $company->id,
                    'employee_id' => $employeeId,
                    'work_date' => $date->toDateString(),
                    'override_in_at' => null,
                    'override_out_at' => null,
                    'generation_kind' => 'calculated',
                    'correction_id' => null,
                    'previous_version_id' => null,
                    'calculated_at' => $now,
                    'created_at' => $now,
                ];
                $results[] = ['id' => $this->id(), 'company_id' => $company->id, 'employee_id' => $employeeId, 'work_date' => $date->toDateString(), 'current_version_id' => $versionId, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($versions, 500) as $chunk) {
            DB::table('attendance_day_result_versions')->insert($chunk);
        }
        foreach (array_chunk($results, 500) as $chunk) {
            DB::table('attendance_day_results')->insert($chunk);
        }

        return [$company, [
            'employees' => count($employees),
            'punch_identities' => count($identities),
            'punch_events' => count($events),
            'attendance_day_result_versions' => count($versions),
            'attendance_day_results' => count($results),
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $companyId, string $identityId, string $actorId, Carbon $at, string $now): array
    {
        return ['id' => $this->id(), 'company_id' => $companyId, 'punch_identity_id' => $identityId, 'source_name' => 'bench-0 synthetic device', 'event_at' => $at->copy()->utc()->format('Y-m-d H:i:sP'), 'ingested_at' => $now, 'source_event_id' => null, 'acting_user_id' => $actorId, 'withdrawal_status' => 'accepted', 'created_at' => $now];
    }

    /**
     * @return array{0: int, 1: float, 2: int}
     */
    private function measure(callable $work, bool $count): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        self::$queries = 0;
        self::$counting = $count;
        $start = hrtime(true);
        try {
            $work();
        } finally {
            self::$counting = false;
        }

        return [self::$queries, $this->seconds($start), memory_get_peak_usage(true)];
    }

    private function listen(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (self::$counting) {
                self::$queries++;
            }
        });
    }

    private function seconds(int $start): float
    {
        return (hrtime(true) - $start) / 1e9;
    }

    private function id(): string
    {
        return strtoupper((string) Str::ulid());
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function writeResult(string $label, array $result): void
    {
        $path = getenv('BENCH_OUTPUT') ?: sys_get_temp_dir().DIRECTORY_SEPARATOR.'bench0-results.json';
        $all = is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
        $all['dataset_'.$label] = $result;
        $all['written_at'] = now()->toIso8601String();
        file_put_contents($path, json_encode($all, JSON_PRETTY_PRINT));
    }
}
