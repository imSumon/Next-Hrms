<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Initial calculation of expected employee-days that have no result yet.
 * Candidates come from the period report's expected days, so batch processing
 * and period finalization agree on what is missing. Existing results are never
 * touched; each day goes through the normal day calculation.
 */
class AttendanceBatchCalculation
{
    public int $maxEmployeeDays = 500;

    public function __construct(
        private AttendanceDayProcessor $processor,
        private AttendancePeriodReport $report,
        private AttendanceSelection $selection,
    ) {}

    /**
     * Read-only. The preview token changes whenever a candidate appears, is
     * calculated elsewhere, or would calculate differently.
     *
     * @param  list<string>|null  $employeeIds
     * @return array{from: string, to: string, employee_ids: list<string>|null, limit: int, totals: array<string, int>, days: list<array<string, mixed>>, preview_token: string}
     */
    public function preview(string $companyId, string $from, string $to, ?array $employeeIds): array
    {
        [$first, $last] = $this->selection->range($from, $to);
        $employeeIds = $this->selection->employees($companyId, $employeeIds);
        $policy = $this->processor->policy($companyId);
        $expected = $this->report->expectedDays($companyId, $policy, $first->toDateString(), $last->toDateString());
        if ($employeeIds !== null) {
            $expected = array_filter($expected, fn (array $day): bool => in_array($day['employee_id'], $employeeIds, true));
        }
        $existing = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $last->toDateString())
            ->get(['employee_id', 'work_date'])
            ->mapWithKeys(fn (AttendanceDayResult $result): array => [$result->employee_id.'|'.$result->work_date->toDateString() => true])
            ->all();
        $candidates = array_diff_key($expected, $existing);
        $alreadyCalculated = count($expected) - count($candidates);
        if (count($candidates) > $this->maxEmployeeDays) {
            throw ValidationException::withMessages([
                'work_date' => 'The selection has '.count($candidates).' employee-days to calculate. Narrow the dates or employees to at most '.$this->maxEmployeeDays.'.',
            ]);
        }
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_start', '<=', $last->toDateString())
            ->whereDate('period_end', '>=', $first->toDateString())
            ->get();
        $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', array_unique(array_column($candidates, 'employee_id')))->get()->keyBy('id');

        $days = [];
        foreach ($candidates as $candidate) {
            $workDate = $candidate['work_date'];
            $proposed = null;
            $reasons = [];
            if ($finalized->contains(fn (AttendancePeriod $period): bool => $period->period_start->toDateString() <= $workDate && $period->period_end->toDateString() >= $workDate)) {
                $outcome = 'blocked';
                $reasons[] = 'The attendance period is finalized.';
            } else {
                try {
                    $proposed = $this->processor->preview($companyId, $candidate['employee_id'], $workDate);
                    $outcome = 'ready';
                } catch (ValidationException $exception) {
                    $outcome = 'error';
                    $reasons = $this->selection->messages($exception);
                }
            }
            $employee = $employees->get($candidate['employee_id']);
            $days[] = [
                'employee_id' => $candidate['employee_id'],
                'employee_code' => $employee?->employee_code,
                'display_name' => $employee?->display_name,
                'work_date' => $workDate,
                'proposed' => $proposed,
                'outcome' => $outcome,
                'reasons' => $reasons,
            ];
        }

        $totals = ['expected' => count($expected), 'ready' => 0, 'already_calculated' => $alreadyCalculated, 'blocked' => 0, 'error' => 0];
        foreach ($days as $day) {
            $totals[$day['outcome']]++;
        }

        return [
            'from' => $first->toDateString(),
            'to' => $last->toDateString(),
            'employee_ids' => $employeeIds,
            'limit' => $this->maxEmployeeDays,
            'totals' => $totals,
            'days' => $days,
            'preview_token' => hash('sha256', (string) json_encode([
                $first->toDateString(),
                $last->toDateString(),
                $employeeIds,
                $alreadyCalculated,
                array_map(fn (array $day): array => [$day['employee_id'], $day['work_date'], $day['outcome'], $day['proposed']], $days),
            ])),
        ];
    }

    /**
     * Revalidate the preview, then create the first result for each ready day
     * in its own transaction. A failed day does not stop the others; running
     * the same selection again only picks up days that still have no result.
     *
     * @param  list<string>|null  $employeeIds
     * @return array<string, mixed>
     */
    public function execute(string $companyId, string $from, string $to, ?array $employeeIds, string $previewToken, string $reason): array
    {
        $preview = $this->preview($companyId, $from, $to, $employeeIds);
        if (! hash_equals($preview['preview_token'], $previewToken)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Attendance changed after the preview. Review the refreshed preview and confirm again.',
                'stale' => true,
                'preview' => $preview,
            ], 409));
        }

        $operationId = strtoupper((string) Str::ulid());
        $outcome = ['processed' => [], 'blocked' => [], 'failed' => []];
        try {
            foreach ($preview['days'] as $day) {
                $row = ['employee_id' => $day['employee_id'], 'work_date' => $day['work_date']];
                if ($day['outcome'] !== 'ready') {
                    $outcome[$day['outcome'] === 'blocked' ? 'blocked' : 'failed'][] = $row + ['reasons' => $day['reasons']];

                    continue;
                }
                try {
                    $version = $this->processor->calculateInitial($companyId, $day['employee_id'], $day['work_date']);
                    $outcome['processed'][] = $row + ['version_id' => $version->id];
                } catch (ValidationException $exception) {
                    $outcome['failed'][] = $row + ['reasons' => $this->selection->messages($exception)];
                } catch (QueryException) {
                    $outcome['failed'][] = $row + ['reasons' => ['The day could not be saved. Preview again and retry.']];
                }
            }
        } finally {
            $counts = ['processed' => count($outcome['processed']), 'skipped' => $preview['totals']['already_calculated'], 'blocked' => count($outcome['blocked']), 'failed' => count($outcome['failed'])];
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                AuditEvent::SUBJECT_ATTENDANCE_BATCH,
                $operationId,
                AuditEvent::ACTION_ATTENDANCE_BATCH_PROCESSED,
                null,
                [
                    'from' => $preview['from'],
                    'to' => $preview['to'],
                    'employee_ids' => $preview['employee_ids'],
                    'counts' => $counts,
                    'processed' => $outcome['processed'],
                    'failed' => $outcome['failed'],
                ],
                $reason,
            );
        }

        return [
            'operation_id' => $operationId,
            'from' => $preview['from'],
            'to' => $preview['to'],
            'counts' => $counts,
        ] + $outcome;
    }
}
