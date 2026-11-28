<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceLeaveImpact;
use App\Models\AttendanceMissingPunchRequest;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Preview and recalculate existing day results for a company, an optional set
 * of employees and a bounded date range. Every day goes through the normal day
 * calculation, so finalized periods, approved corrections, raw punches and
 * version history are protected exactly as for a single day.
 */
class AttendanceRecalculation
{
    public int $maxEmployeeDays = 500;

    /**
     * @var array<string, string>
     */
    public const CHANGE_LABELS = [
        'status_code' => 'Status',
        'incomplete' => 'Completeness',
        'late_seconds' => 'Late time',
        'early_seconds' => 'Early leave',
        'shift_version_id' => 'Shift',
        'day_kind' => 'Day type',
        'selected_in_event_id' => 'Selected punches',
        'selected_out_event_id' => 'Selected punches',
        'roster_source_day_id' => 'Roster window',
        'override_in_request_id' => 'Missing-punch time',
        'override_out_request_id' => 'Missing-punch time',
        'leave_request_id' => 'Leave',
        'leave_portion' => 'Leave',
        'second_half_leave_request_id' => 'Leave',
        // ATT-CALC-LOGIC-05: also used by the freshness check before finalization.
        'unclassified_event_id' => 'Single-punch classification',
        'single_punch_basis' => 'Single-punch classification',
    ];

    public function __construct(private AttendanceDayProcessor $processor, private AttendanceSelection $selection) {}

    /**
     * Read-only. The preview token changes whenever a current result, an
     * outcome or a proposed value changes.
     *
     * @param  list<string>|null  $employeeIds
     * @return array{from: string, to: string, employee_ids: list<string>|null, limit: int, totals: array<string, int>, days: list<array<string, mixed>>, preview_token: string}
     */
    public function preview(string $companyId, string $from, string $to, ?array $employeeIds): array
    {
        [$first, $last] = $this->selection->range($from, $to);
        $employeeIds = $this->selection->employees($companyId, $employeeIds);
        $this->processor->policy($companyId);
        $results = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $last->toDateString())
            ->when($employeeIds !== null, fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->with(['employee', 'currentVersion'])
            ->orderBy('work_date')
            ->orderBy('employee_id')
            ->get();
        if ($results->count() > $this->maxEmployeeDays) {
            throw ValidationException::withMessages([
                'work_date' => 'The selection has '.$results->count().' calculated employee-days. Narrow the dates or employees to at most '.$this->maxEmployeeDays.'.',
            ]);
        }
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_start', '<=', $last->toDateString())
            ->whereDate('period_end', '>=', $first->toDateString())
            ->get();
        $pendingCorrections = $this->pendingKeys(AttendanceCorrection::query()->where('correction_state', 'submitted'), $companyId, $first, $last);
        $pendingMissingPunches = $this->pendingKeys(AttendanceMissingPunchRequest::query()->where('request_state', 'submitted'), $companyId, $first, $last);
        $pendingLeaveImpacts = $this->pendingKeys(AttendanceLeaveImpact::query()->where('state', AttendanceLeaveImpact::PENDING), $companyId, $first, $last);

        $days = $results->map(function (AttendanceDayResult $result) use ($companyId, $finalized, $pendingCorrections, $pendingMissingPunches, $pendingLeaveImpacts): array {
            $workDate = $result->work_date->toDateString();
            $key = $result->employee_id.'|'.$workDate;
            $reasons = [];
            if ($finalized->contains(fn (AttendancePeriod $period): bool => $period->period_start->toDateString() <= $workDate && $period->period_end->toDateString() >= $workDate)) {
                $reasons[] = 'The attendance period is finalized.';
            }
            if ($result->currentVersion?->generation_kind === 'correction') {
                $reasons[] = isset($pendingLeaveImpacts[$key])
                    ? 'An approved correction is the current result and a leave change is pending. Use Keep Correction or Supersede Correction.'
                    : 'An approved correction is the current result.';
            }
            if (isset($pendingCorrections[$key])) {
                $reasons[] = 'A correction is waiting for a decision.';
            }
            if (isset($pendingMissingPunches[$key])) {
                $reasons[] = 'A missing-punch request is waiting for review.';
            }

            return $this->day($companyId, $result, $reasons);
        })->values()->all();

        $totals = ['selected' => count($days), 'change' => 0, 'unchanged' => 0, 'blocked' => 0, 'error' => 0];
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
                array_map(fn (array $day): array => [$day['employee_id'], $day['work_date'], $day['current_version_id'], $day['outcome'], $day['proposed']], $days),
            ])),
        ];
    }

    /**
     * Revalidate the preview, then recalculate each changed day in its own
     * transaction. A failed day does not stop the others; repeating the same
     * selection only touches days that still differ.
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
        $outcome = ['recalculated' => [], 'skipped' => [], 'blocked' => [], 'failed' => []];
        try {
            foreach ($preview['days'] as $day) {
                $row = ['employee_id' => $day['employee_id'], 'work_date' => $day['work_date']];
                if ($day['outcome'] === 'unchanged') {
                    $outcome['skipped'][] = $row;

                    continue;
                }
                if ($day['outcome'] !== 'change') {
                    $outcome[$day['outcome'] === 'blocked' ? 'blocked' : 'failed'][] = $row + ['reasons' => $day['reasons']];

                    continue;
                }
                try {
                    $version = $this->processor->calculate($companyId, $day['employee_id'], $day['work_date'], $day['current_version_id']);
                    $outcome['recalculated'][] = $row + ['previous_version_id' => $day['current_version_id'], 'version_id' => $version->id];
                } catch (ValidationException $exception) {
                    $outcome['failed'][] = $row + ['reasons' => $this->selection->messages($exception)];
                } catch (QueryException) {
                    $outcome['failed'][] = $row + ['reasons' => ['The day could not be saved. Try again.']];
                }
            }
        } finally {
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                AuditEvent::SUBJECT_ATTENDANCE_RECALCULATION,
                $operationId,
                AuditEvent::ACTION_ATTENDANCE_RECALCULATION_COMPLETED,
                null,
                [
                    'from' => $preview['from'],
                    'to' => $preview['to'],
                    'employee_ids' => $preview['employee_ids'],
                    'counts' => array_map('count', $outcome),
                    'recalculated' => $outcome['recalculated'],
                    'failed' => $outcome['failed'],
                ],
                $reason,
            );
        }

        return [
            'operation_id' => $operationId,
            'from' => $preview['from'],
            'to' => $preview['to'],
            'counts' => array_map('count', $outcome),
        ] + $outcome;
    }

    /**
     * @param  list<string>  $reasons
     * @return array<string, mixed>
     */
    private function day(string $companyId, AttendanceDayResult $result, array $reasons): array
    {
        $current = $result->currentVersion;
        $workDate = $result->work_date->toDateString();
        $proposed = null;
        $outcome = 'blocked';
        if ($reasons === [] && $current instanceof AttendanceDayResultVersion) {
            try {
                $proposed = $this->processor->preview($companyId, $result->employee_id, $workDate);
                $outcome = $this->processor->matches($current, $proposed) ? 'unchanged' : 'change';
                $reasons = $outcome === 'change' ? $this->changes($current, $proposed) : [];
            } catch (ValidationException $exception) {
                $outcome = 'error';
                $reasons = $this->selection->messages($exception);
            }
        }

        return [
            'employee_id' => $result->employee_id,
            'employee_code' => $result->employee?->employee_code,
            'display_name' => $result->employee?->display_name,
            'work_date' => $workDate,
            'current_version_id' => $result->current_version_id,
            'current' => $current instanceof AttendanceDayResultVersion ? [
                'status_code' => $current->status_code,
                'incomplete' => $current->incomplete,
                'late_seconds' => $current->late_seconds,
                'early_seconds' => $current->early_seconds,
                'day_kind' => $current->day_kind,
                'shift_version_id' => $current->shift_version_id,
                'generation_kind' => $current->generation_kind,
                'leave_portion' => $current->leave_portion,
            ] : null,
            'proposed' => $proposed,
            'outcome' => $outcome,
            'reasons' => $reasons,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @return list<string>
     */
    private function changes(AttendanceDayResultVersion $current, array $proposed): array
    {
        $labels = [];
        foreach (self::CHANGE_LABELS as $field => $label) {
            if (array_key_exists($field, $proposed) && $current->getAttribute($field) !== $proposed[$field]) {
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
