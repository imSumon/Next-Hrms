<?php

namespace App\Attendance;

use App\Employees\EmploymentEligibility;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceLeaveImpact;
use App\Models\AttendanceMissingPunchRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Read-only check that every calculated employee-day in a range still matches
 * a fresh calculation from the current schedule, calendar, punches and leave.
 *
 * Only days that already have a result are examined; days without a result
 * belong to the period report's missing-result and unprocessed-punch checks.
 * Days with a pending correction, missing-punch request or leave impact are
 * skipped because those already block finalization. An approved correction is
 * never recalculated: its conflict is judged against the calculated version it
 * corrected, so a difference means the inputs changed after HR corrected it.
 */
class AttendanceFreshnessCheck
{
    public function __construct(private AttendanceDayProcessor $processor) {}

    /**
     * @return array{
     *     stale: list<array{employee_id: string, employee_code: ?string, work_date: string, changes: list<string>}>,
     *     unevaluable: list<array{employee_id: string, employee_code: ?string, work_date: string, changes: list<string>}>,
     *     correction_conflicts: list<array{employee_id: string, employee_code: ?string, work_date: string, changes: list<string>}>
     * }
     */
    public function check(string $companyId, string $from, string $to): array
    {
        // A new in-memory cache for this invocation only; discarded when it returns or throws.
        return (new AttendanceEvaluationCache)->run(fn (AttendanceEvaluationCache $cache): array => $this->evaluate($cache, $companyId, $from, $to));
    }

    /**
     * @return array{stale: list<array<string, mixed>>, unevaluable: list<array<string, mixed>>, correction_conflicts: list<array<string, mixed>>}
     */
    private function evaluate(AttendanceEvaluationCache $cache, string $companyId, string $from, string $to): array
    {
        $first = Carbon::parse($from)->startOfDay();
        $last = Carbon::parse($to)->startOfDay();
        $pending = $this->pendingKeys(AttendanceCorrection::query()->where('correction_state', 'submitted'), $companyId, $first, $last)
            + $this->pendingKeys(AttendanceMissingPunchRequest::query()->where('request_state', 'submitted'), $companyId, $first, $last)
            + $this->pendingKeys(AttendanceLeaveImpact::query()->where('state', AttendanceLeaveImpact::PENDING), $companyId, $first, $last);

        $outcome = ['stale' => [], 'unevaluable' => [], 'correction_conflicts' => []];
        $results = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $last->toDateString())
            ->with(['employee', 'currentVersion'])
            ->orderBy('employee_id')
            ->orderBy('work_date')
            ->get();

        // Per employee, so each employee's resolved schedules are reused by the
        // neighbouring days and then released; the lists are re-sorted below.
        $employeeId = null;
        foreach ($results as $result) {
            if ($result->employee_id !== $employeeId) {
                if ($employeeId !== null) {
                    $cache->forgetPrefix('resolve|'.$companyId.'|'.$employeeId.'|');
                    $cache->forgetPrefix('employee|'.$companyId.'|'.$employeeId);
                }
                $employeeId = $result->employee_id;
            }
            $workDate = $result->work_date->toDateString();
            $current = $result->currentVersion;
            if (isset($pending[$result->employee_id.'|'.$workDate]) || ! $current instanceof AttendanceDayResultVersion) {
                continue;
            }
            // ATT-FIX-01B (H8): a result outside employment dates is reported once, by the
            // period report's ineligible_results blocker, not again as stale or unevaluable.
            if (app(EmploymentEligibility::class)->eligibleOn($companyId, $result->employee_id, $workDate) !== true) {
                continue;
            }
            $isCorrection = $current->generation_kind === 'correction';
            $baseline = $isCorrection ? $this->correctedBase($current) : $current;
            if ($baseline === null) {
                continue;
            }
            $row = ['employee_id' => $result->employee_id, 'employee_code' => $result->employee?->employee_code, 'work_date' => $workDate];

            try {
                $proposed = $this->processor->preview($companyId, $result->employee_id, $workDate);
            } catch (ValidationException $exception) {
                $outcome[$isCorrection ? 'correction_conflicts' : 'unevaluable'][] = $row + ['changes' => array_values(array_unique($exception->validator->errors()->all()))];

                continue;
            }
            if ($this->processor->matches($baseline, $proposed)) {
                continue;
            }
            $outcome[$isCorrection ? 'correction_conflicts' : 'stale'][] = $row + ['changes' => $this->changes($baseline, $proposed)];
        }

        // Same order as before the per-employee iteration: work date, then employee.
        foreach ($outcome as $list => $days) {
            usort($days, fn (array $a, array $b): int => [$a['work_date'], $a['employee_id']] <=> [$b['work_date'], $b['employee_id']]);
            $outcome[$list] = $days;
        }

        return $outcome;
    }

    /**
     * The nearest earlier version that is not itself a correction.
     */
    private function correctedBase(AttendanceDayResultVersion $version): ?AttendanceDayResultVersion
    {
        $seen = [];
        while ($version->generation_kind === 'correction') {
            if ($version->previous_version_id === null || isset($seen[$version->id])) {
                return null;
            }
            $seen[$version->id] = true;
            $version = AttendanceDayResultVersion::query()
                ->where('company_id', $version->company_id)
                ->find($version->previous_version_id);
            if (! $version instanceof AttendanceDayResultVersion) {
                return null;
            }
        }

        return $version;
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return list<string>
     */
    private function changes(AttendanceDayResultVersion $baseline, array $proposed): array
    {
        $labels = [];
        foreach (AttendanceRecalculation::CHANGE_LABELS as $field => $label) {
            if (array_key_exists($field, $proposed) && $baseline->getAttribute($field) !== $proposed[$field]) {
                $labels[$label] = true;
            }
        }

        return array_keys($labels);
    }

    /**
     * @param  Builder<AttendanceCorrection>|Builder<AttendanceMissingPunchRequest>|Builder<AttendanceLeaveImpact>  $query
     * @return array<string, true>
     */
    private function pendingKeys(Builder $query, string $companyId, Carbon $first, Carbon $last): array
    {
        return $query
            ->where('company_id', $companyId)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $last->toDateString())
            ->get(['employee_id', 'work_date'])
            ->mapWithKeys(fn ($row): array => [$row->employee_id.'|'.$row->work_date->toDateString() => true])
            ->all();
    }
}
