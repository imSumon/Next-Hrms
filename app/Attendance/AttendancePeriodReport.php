<?php

namespace App\Attendance;

use App\Employees\EmploymentEligibility;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceMissingPunchRequest;
use App\Models\AttendancePolicy;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOffAssignment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\PunchEvent;
use App\Models\ShiftAssignmentCandidate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AttendancePeriodReport
{
    public const CLASS_PRESENT = 'present';

    public const CLASS_INCOMPLETE = 'incomplete';

    public const CLASS_NON_WORKING = 'non_working';

    public const CLASS_OTHER = 'other';

    public const CLASS_LEAVE = 'leave';

    public const CLASS_HALF_LEAVE = 'half_leave';

    /**
     * @var list<string>
     */
    public const CLASSES = [self::CLASS_PRESENT, self::CLASS_INCOMPLETE, self::CLASS_NON_WORKING, self::CLASS_OTHER, self::CLASS_LEAVE, self::CLASS_HALF_LEAVE];

    /**
     * @var list<string>
     */
    public const NON_WORKING_DAY_KINDS = ['weekly_off', 'holiday', 'roster_off'];

    /**
     * Classify a current day-result version for the report, the dashboard and
     * the payroll handoff from the day's currently effective leave (see
     * effectiveLeave()): an approved correction
     * keeps the leave quantity of still-approved leave, and a historical
     * reference to cancelled leave counts nothing.
     *
     * @param  array{units: int, leave_request_ids: list<string>, primary_leave_request_id: string}|null  $effectiveLeave
     */
    public function effectiveDayClass(AttendancePolicy $policy, AttendanceDayResultVersion $version, ?array $effectiveLeave): string
    {
        return $this->classFor($policy, $version, $effectiveLeave['units'] ?? 0);
    }

    /**
     * Leave is not applied on a non-working day; an incomplete worked half stays
     * visible through the version's incomplete flag.
     */
    private function classFor(AttendancePolicy $policy, AttendanceDayResultVersion $version, int $units): string
    {
        if (in_array($version->day_kind, self::NON_WORKING_DAY_KINDS, true)) {
            return self::CLASS_NON_WORKING;
        }
        if ($units >= 2) {
            return self::CLASS_LEAVE;
        }
        if ($units === 1) {
            return self::CLASS_HALF_LEAVE;
        }
        if ($policy->isNonWorkingStatus($version->status_code)) {
            return self::CLASS_NON_WORKING;
        }
        if ($version->incomplete || ($version->status_code !== null && $version->status_code === $policy->incomplete_status_code)) {
            return self::CLASS_INCOMPLETE;
        }
        if ($version->status_code !== null && $version->status_code === $policy->present_status_code) {
            return self::CLASS_PRESENT;
        }

        return self::CLASS_OTHER;
    }

    /**
     * Currently effective leave per employee-day: active chargeable half-day
     * slots of approved requests, read in one query for the range.
     *
     * @return array<string, array{units: int, leave_request_ids: list<string>, primary_leave_request_id: string}>
     */
    public function effectiveLeave(string $companyId, string $from, string $to): array
    {
        $slots = LeaveRequestDay::query()
            ->join('leave_requests', function ($join): void {
                $join->on('leave_requests.company_id', '=', 'leave_request_days.company_id')
                    ->on('leave_requests.id', '=', 'leave_request_days.leave_request_id');
            })
            ->where('leave_request_days.company_id', $companyId)
            ->where('leave_request_days.active', true)
            ->where('leave_request_days.chargeable', true)
            ->where('leave_requests.state', LeaveRequest::APPROVED)
            ->whereDate('leave_request_days.leave_date', '>=', $from)
            ->whereDate('leave_request_days.leave_date', '<=', $to)
            ->orderBy('leave_request_days.slot')
            ->get(['leave_request_days.employee_id', 'leave_request_days.leave_date', 'leave_request_days.leave_request_id']);
        $effective = [];
        foreach ($slots as $slot) {
            $key = $slot->employee_id.'|'.$slot->leave_date->toDateString();
            $entry = $effective[$key] ?? ['units' => 0, 'leave_request_ids' => [], 'primary_leave_request_id' => (string) $slot->leave_request_id];
            $entry['units']++;
            if (! in_array((string) $slot->leave_request_id, $entry['leave_request_ids'], true)) {
                $entry['leave_request_ids'][] = (string) $slot->leave_request_id;
            }
            $effective[$key] = $entry;
        }

        return $effective;
    }

    /**
     * The leave request a leave or half-leave line is attributed to: the
     * version's own reference while it is effective, otherwise the effective
     * request for the day.
     *
     * @param  array{units: int, leave_request_ids: list<string>, primary_leave_request_id: string}|null  $effectiveLeave
     */
    public function leaveRequestFor(AttendanceDayResultVersion $version, ?array $effectiveLeave): ?string
    {
        if ($effectiveLeave === null) {
            return null;
        }

        return in_array($version->leave_request_id, $effectiveLeave['leave_request_ids'], true)
            ? $version->leave_request_id
            : $effectiveLeave['primary_leave_request_id'];
    }

    /**
     * The second-half request of a day made of two separately approved half-day
     * requests, attributed beside leaveRequestFor().
     *
     * @param  array{units: int, leave_request_ids: list<string>, primary_leave_request_id: string}|null  $effectiveLeave
     */
    public function secondHalfLeaveRequestFor(?string $leaveRequestId, ?array $effectiveLeave): ?string
    {
        $others = array_values(array_diff($effectiveLeave['leave_request_ids'] ?? [], [$leaveRequestId]));

        return $leaveRequestId !== null && count($others) === 1 ? $others[0] : null;
    }

    private function correctionOutcomeWarning(?string $outcome, bool $punchEvidence): ?string
    {
        if (in_array($outcome, ['worked', 'not_worked'], true)) {
            return null;
        }
        $warning = $outcome === null
            ? 'Approved before correction outcomes were recorded; worked status comes from punch evidence.'
            : 'The approved status is not a holiday or weekly-off attendance code; worked status comes from punch evidence.';

        return $punchEvidence ? $warning : $warning.' There is no punch evidence, so the day counts as not worked.';
    }

    /**
     * @return array{
     *     from: string,
     *     to: string,
     *     employees: list<array<string, mixed>>,
     *     totals: array<string, int>,
     *     reconciled: bool,
     *     exceptions: list<array<string, mixed>>,
     *     missing_results: list<array{employee_id: string, employee_code: ?string, work_date: string}>,
     *     pending_corrections: list<array{id: string, employee_id: string, work_date: string}>,
     *     pending_missing_punch_requests: list<array{id: string, employee_id: string, work_date: string, punch_side: string}>,
     *     missing_punch_conflicts: list<array{employee_id: string, work_date: string, punch_sides: list<string>}>,
     *     unprocessed_punches: list<array{employee_id: string, work_date: string, event_count: int}>,
     *     unclassified_punches: list<array{employee_id: string, employee_code: ?string, work_date: string, unclassified_event_id: string, status_code: ?string, generation_kind: string, blocking: bool}>,
     *     pending_punch_attributions: list<array<string, mixed>>,
     *     raw_event_count: int,
     *     selected_event_count: int
     * }
     */
    public function build(string $companyId, string $from, string $to): array
    {
        $this->assertRange($from, $to);
        $policy = app(AttendanceDayProcessor::class)->policy($companyId);
        $results = $this->results($companyId, $from, $to);
        $employees = Employee::query()->where('company_id', $companyId)->get()->keyBy('id');
        $scheduled = $this->scheduledDays($companyId, $policy, $from, $to);
        $expected = $this->eligibleOnly($companyId, $scheduled);
        $resultKeys = [];
        $rows = [];
        $exceptions = [];
        $review = [];
        $correctionReview = [];
        $selected = [];
        $unclassified = [];
        $totals = ['expected' => count($expected), 'processed' => 0] + array_fill_keys(self::CLASSES, 0) + ['leave_half_units' => 0, 'half_leave_incomplete' => 0, 'late_seconds' => 0];
        $leaveReview = [];
        $effectiveLeave = $this->effectiveLeave($companyId, $from, $to);
        foreach ($results as $result) {
            $version = $result->currentVersion;
            if (! $version instanceof AttendanceDayResultVersion) {
                continue;
            }
            $workDate = $result->work_date->toDateString();
            $resultKeys[$result->employee_id.'|'.$workDate] = true;
            $dayLeave = $effectiveLeave[$result->employee_id.'|'.$workDate] ?? null;
            $class = $this->effectiveDayClass($policy, $version, $dayLeave);
            foreach (array_filter([$version->leave_request_id, $version->getAttribute('second_half_leave_request_id')]) as $reference) {
                if (in_array($reference, $dayLeave['leave_request_ids'] ?? [], true)) {
                    continue;
                }
                $leaveReview[] = [
                    'kind' => 'leave_reference_not_effective',
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'leave_request_id' => $reference,
                    'status_code' => $version->status_code,
                    'generation_kind' => $version->generation_kind,
                ];
            }
            $row = $rows[$result->employee_id] ?? $this->emptyRow($result->employee_id, $employees->get($result->employee_id));
            $row['processed']++;
            $row[$class]++;
            $row['late_seconds'] += $version->late_seconds ?? 0;
            if ($version->generation_kind === 'correction') {
                $row['corrected']++;
            }
            $rows[$result->employee_id] = $row;
            $totals['processed']++;
            $totals[$class]++;
            $totals['late_seconds'] += $version->late_seconds ?? 0;
            $units = self::leaveHalfUnits($class);
            $row['leave_half_units'] += $units;
            $totals['leave_half_units'] += $units;
            if ($class === self::CLASS_HALF_LEAVE && $version->incomplete) {
                $row['half_leave_incomplete']++;
                $totals['half_leave_incomplete']++;
            }
            $rows[$result->employee_id] = $row;
            if ($class === self::CLASS_LEAVE && ($version->selected_in_event_id !== null || $version->override_in_request_id !== null || $version->override_out_request_id !== null)) {
                $leaveReview[] = [
                    'kind' => 'punches_on_full_day_leave',
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'leave_request_id' => $version->leave_request_id,
                    'status_code' => $version->status_code,
                ];
            }
            foreach ([$version->selected_in_event_id, $version->selected_out_event_id] as $eventId) {
                if ($eventId !== null) {
                    $selected[$eventId] = true;
                }
            }
            $punchEvidence = $version->selected_in_event_id !== null || $version->override_in_request_id !== null;
            if (in_array($version->day_kind, self::NON_WORKING_DAY_KINDS, true) && $punchEvidence) {
                $review[] = [
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'day_kind' => $version->day_kind,
                    'status_code' => $version->status_code,
                    'selected_in_event_id' => $version->selected_in_event_id,
                    'selected_out_event_id' => $version->selected_out_event_id,
                    'override_in_request_id' => $version->override_in_request_id,
                ];
            }
            if ($version->generation_kind === 'correction' && $class === self::CLASS_NON_WORKING) {
                $outcome = $version->getAttribute('approved_non_working_outcome');
                $correctionReview[] = [
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'day_kind' => $version->day_kind,
                    'status_code' => $version->status_code,
                    'correction_id' => $version->correction_id,
                    'approved_non_working_outcome' => $outcome,
                    'punch_evidence' => $punchEvidence,
                    'treated_as_worked' => $version->workedOnNonWorkingDay(),
                    'warning' => $this->correctionOutcomeWarning($outcome, $punchEvidence),
                ];
            }
            $unclassifiedEventId = $version->getAttribute('unclassified_event_id');
            if ($class === self::CLASS_INCOMPLETE) {
                $exceptions[] = [
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'status_code' => $version->status_code,
                    'incomplete' => $version->incomplete,
                    'missing' => $this->missingSides($version),
                    'unclassified_event_id' => $unclassifiedEventId,
                ];
            }
            // ATT-CALC-LOGIC-05 (D1), strict per ATT-CALC-LOGIC-08: an unclassified single punch on
            // the current version stays visible as recorded evidence and always blocks
            // finalization. A status correction alone does not resolve it; only a version that
            // gives the punch a side (an approved missing-punch time) does.
            if ($unclassifiedEventId !== null) {
                $unclassified[] = [
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'unclassified_event_id' => $unclassifiedEventId,
                    'status_code' => $version->status_code,
                    'generation_kind' => $version->generation_kind,
                    'blocking' => true,
                ];
            }
        }
        $missing = [];
        foreach ($expected as $key => $day) {
            if (! isset($resultKeys[$key])) {
                $missing[] = [
                    'employee_id' => $day['employee_id'],
                    'employee_code' => $employees->get($day['employee_id'])?->employee_code,
                    'work_date' => $day['work_date'],
                ];
            }
            $row = $rows[$day['employee_id']] ?? $this->emptyRow($day['employee_id'], $employees->get($day['employee_id']));
            $row['expected']++;
            $rows[$day['employee_id']] = $row;
        }
        $events = $this->events($companyId, $policy, $from, $to);
        ksort($rows);

        return [
            'from' => $from,
            'to' => $to,
            'employees' => array_values($rows),
            'totals' => $totals,
            'reconciled' => $totals['processed'] === array_sum(array_intersect_key($totals, array_flip(self::CLASSES)))
                && $totals['leave_half_units'] === 2 * $totals[self::CLASS_LEAVE] + $totals[self::CLASS_HALF_LEAVE],
            'exceptions' => $exceptions,
            'non_working_attendance_review' => $review,
            'non_working_correction_review' => $correctionReview,
            'leave_review' => array_merge($leaveReview, $this->leaveScheduleMismatches($policy, $effectiveLeave, $results)),
            'pending_leave_impacts' => app(LeaveImpactRegistry::class)->pending($companyId, $from, $to)
                ->map(fn ($impact): array => app(LeaveImpactRegistry::class)->row($impact))
                ->values()
                ->all(),
            'missing_results' => $missing,
            'pending_corrections' => $this->pendingCorrections($companyId, $from, $to),
            'pending_missing_punch_requests' => $this->pendingMissingPunchRequests($companyId, $from, $to),
            'missing_punch_conflicts' => $this->missingPunchConflicts($companyId, $from, $to),
            'unprocessed_punches' => $this->unprocessedPunches($events, $resultKeys, $policy),
            'unclassified_punches' => $unclassified,
            // ATT-CALC-UAT-09: punch attributions waiting for an independent decision.
            'pending_punch_attributions' => app(PunchAttributionRegistry::class)->pending($companyId, $from, $to),
        ] + $this->employmentChecks($companyId, $from, $to, $expected, $results, $employees, $scheduled) + [
            'raw_event_count' => $events->count(),
            'selected_event_count' => count($selected),
        ];
    }

    /**
     * ATT-CALC-LOGIC-05: which side an incomplete day lacks. A side counts as
     * present with a recorded punch or an approved missing-punch time, so an
     * OUT-only day reports 'in', never 'out'. A day whose only punch is
     * unclassified reports 'unclassified'.
     */
    private function missingSides(AttendanceDayResultVersion $version): string
    {
        if ($version->getAttribute('unclassified_event_id') !== null) {
            return 'unclassified';
        }
        $hasIn = $version->selected_in_event_id !== null || $version->override_in_request_id !== null;
        $hasOut = $version->selected_out_event_id !== null || $version->override_out_request_id !== null;

        return match (true) {
            ! $hasIn && ! $hasOut => 'in_and_out',
            ! $hasIn => 'in',
            ! $hasOut => 'out',
            default => 'none',
        };
    }

    /**
     * @return Collection<int, AttendanceDayResult>
     */
    public function results(string $companyId, string $from, string $to): Collection
    {
        return AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->with('currentVersion')
            ->orderBy('work_date')
            ->orderBy('employee_id')
            ->get();
    }

    public function assertRange(string $from, string $to): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) {
            throw ValidationException::withMessages([
                'period_end' => 'The range needs a start date and an end date on or after it.',
            ]);
        }
    }

    /**
     * Employee-days the company shift rule expects a result for.
     *
     * @return array<string, array{employee_id: string, work_date: string}>
     */
    /**
     * Employee-days the schedule expects, matching ScheduleResolver: roster and
     * hybrid use published or legacy-imported roster entries (never drafts);
     * default and hybrid use dated assignments within their range and the
     * undated default for every day.
     */
    public function expectedDays(string $companyId, AttendancePolicy $policy, string $from, string $to): array
    {
        return $this->eligibleOnly($companyId, $this->scheduledDays($companyId, $policy, $from, $to));
    }

    /**
     * ATT-FIX-01B2 (H8): only dates inside a recorded employment episode are expected. An
     * employee with no recorded episode is undetermined: none of their days is expected (so
     * none is ever classified absent) and build() reports them as a closing blocker.
     *
     * @param  array<string, array{employee_id: string, work_date: string}>  $days
     * @return array<string, array{employee_id: string, work_date: string}>
     */
    public function eligibleOnly(string $companyId, array $days): array
    {
        $ranges = app(EmploymentEligibility::class)->ranges($companyId, array_values(array_unique(array_column($days, 'employee_id'))));

        return array_filter($days, fn (array $day): bool => isset($ranges[$day['employee_id']]) && EmploymentEligibility::covers($ranges[$day['employee_id']], $day['work_date']));
    }

    /**
     * The days the schedule (assignments, published roster, calendar) expects, before the
     * employment check.
     *
     * @return array<string, array{employee_id: string, work_date: string}>
     */
    private function scheduledDays(string $companyId, AttendancePolicy $policy, string $from, string $to): array
    {
        $expected = [];
        $first = Carbon::parse($from)->startOfDay();
        $last = Carbon::parse($to)->startOfDay();
        $add = function (string $employeeId, Carbon $day) use (&$expected): void {
            $expected[$employeeId.'|'.$day->toDateString()] = ['employee_id' => $employeeId, 'work_date' => $day->toDateString()];
        };

        if (in_array($policy->shift_winner, ['roster', 'hybrid'], true)) {
            $entries = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('candidate_kind', 'roster')
                ->where(fn ($query) => $query->whereNull('roster_state')->orWhere('roster_state', 'published'))
                ->whereDate('roster_work_date', '>=', $first->toDateString())
                ->whereDate('roster_work_date', '<=', $last->toDateString())
                ->get();
            foreach ($entries as $entry) {
                $add($entry->employee_id, Carbon::parse($entry->roster_work_date));
            }
        }

        if ($policy->shift_winner === 'roster' && $policy->punch_selection !== 'margin_first_and_last') {
            foreach ($this->calendarNonWorkingDays($companyId, $policy, $first, $last) as $day) {
                $add($day['employee_id'], $day['work_date']);
            }
        }

        if (in_array($policy->shift_winner, ['default', 'hybrid'], true)) {
            $assignments = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('candidate_kind', 'default')
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhere(fn ($dated) => $dated
                    ->whereDate('effective_from', '<=', $last->toDateString())
                    ->where(fn ($open) => $open->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first->toDateString()))))
                ->get();
            foreach ($assignments as $assignment) {
                $start = $assignment->effective_from === null ? $first->copy() : Carbon::parse($assignment->effective_from)->max($first);
                $end = $assignment->effective_to === null ? $last->copy() : Carbon::parse($assignment->effective_to)->min($last);
                for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
                    $add($assignment->employee_id, $day);
                }
            }
        }
        ksort($expected);

        return $expected;
    }

    /**
     * ATT-FIX-01B (H8): employment checks for a period, never changing any result.
     * - ineligible_results: stored results on dates outside the employee's employment (blocks closing and handoff);
     * - unscheduled_employees: employed in the period but with no expected day and no result at all,
     *   i.e. no shift assignment or published roster (blocks closing so they are not silently left out);
     * - employees_without_employment_record: expected days or results for an employee with no
     *   recorded employment episode, so eligibility cannot be determined (ATT-FIX-01B2: blocks closing;
     *   their days are neither expected nor counted absent).
     *
     * @param  array<string, array{employee_id: string, work_date: string}>  $expected
     * @return array{ineligible_results: list<array<string, mixed>>, unscheduled_employees: list<array<string, mixed>>, employees_without_employment_record: list<array<string, mixed>>}
     */
    public function employmentChecks(string $companyId, string $from, string $to, array $expected, $results, $employees, array $scheduled = []): array
    {
        $ranges = app(EmploymentEligibility::class)->ranges($companyId);
        $ineligible = [];
        $unrecorded = [];
        $withResults = [];
        foreach ($results as $result) {
            $withResults[$result->employee_id] = true;
            $workDate = $result->work_date->toDateString();
            if (! isset($ranges[$result->employee_id])) {
                $unrecorded[$result->employee_id] = true;
            } elseif (! EmploymentEligibility::covers($ranges[$result->employee_id], $workDate)) {
                $ineligible[] = [
                    'employee_id' => $result->employee_id,
                    'employee_code' => $employees->get($result->employee_id)?->employee_code,
                    'work_date' => $workDate,
                    'status_code' => $result->currentVersion?->status_code,
                ];
            }
        }
        $expectedEmployees = [];
        foreach ($expected as $day) {
            $expectedEmployees[$day['employee_id']] = true;
        }
        foreach ($scheduled as $day) {
            if (! isset($ranges[$day['employee_id']])) {
                $unrecorded[$day['employee_id']] = true;
            }
        }
        $first = Carbon::parse($from)->startOfDay();
        $last = Carbon::parse($to)->startOfDay();
        $unscheduled = [];
        foreach ($ranges as $employeeId => $employeeRanges) {
            // An employee with results in the period is not silently left out: a removed
            // schedule shows there as a freshness (unevaluable) blocker instead.
            if (isset($expectedEmployees[$employeeId]) || isset($withResults[$employeeId])) {
                continue;
            }
            $eligibleDays = EmploymentEligibility::coveredDays($employeeRanges, $first, $last);
            if ($eligibleDays > 0) {
                $unscheduled[] = ['employee_id' => $employeeId, 'employee_code' => $employees->get($employeeId)?->employee_code, 'eligible_days' => $eligibleDays];
            }
        }
        usort($unscheduled, fn (array $a, array $b): int => [(string) $a['employee_code'], $a['employee_id']] <=> [(string) $b['employee_code'], $b['employee_id']]);
        $withoutRecord = [];
        foreach (array_keys($unrecorded) as $employeeId) {
            $withoutRecord[] = ['employee_id' => $employeeId, 'employee_code' => $employees->get($employeeId)?->employee_code];
        }
        usort($withoutRecord, fn (array $a, array $b): int => [(string) $a['employee_code'], $a['employee_id']] <=> [(string) $b['employee_code'], $b['employee_id']]);

        return ['ineligible_results' => $ineligible, 'unscheduled_employees' => $unscheduled, 'employees_without_employment_record' => $withoutRecord];
    }

    /**
     * Strict roster mode still calculates company holidays and weekly offs for
     * employees with an assigned shift to reference. Each candidate day goes
     * through the processor's schedule resolution, so drafts, working-day
     * exceptions and days without a shift version are left out.
     *
     * @return list<array{employee_id: string, work_date: Carbon}>
     */
    private function calendarNonWorkingDays(string $companyId, AttendancePolicy $policy, Carbon $first, Carbon $last): array
    {
        $calendar = app(CompanyCalendarRegistry::class);
        // GAP-P1-WO-01: an employee weekly-off assignment can make any weekday off,
        // so with one in range every date is a candidate; each is still resolved
        // per employee below.
        $employeeWeeklyOffs = EmployeeWeeklyOffAssignment::query()
            ->where('company_id', $companyId)
            ->where('weekdays', '>', 0)
            ->whereDate('effective_from', '<=', $last->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first->toDateString()))
            ->exists();
        $dates = [];
        for ($day = $first->copy(); $day->lessThanOrEqualTo($last); $day->addDay()) {
            if ($employeeWeeklyOffs || $calendar->classify($companyId, $day)['day_kind'] !== 'working') {
                $dates[] = $day->copy();
            }
        }
        if ($dates === []) {
            return [];
        }
        $employeeIds = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'default')
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere(fn ($dated) => $dated
                ->whereDate('effective_from', '<=', $last->toDateString())
                ->where(fn ($open) => $open->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first->toDateString()))))
            ->distinct()
            ->pluck('employee_id');
        $resolver = app(ScheduleResolver::class);
        $days = [];
        foreach ($employeeIds as $employeeId) {
            foreach ($dates as $date) {
                try {
                    $resolved = $resolver->resolve($companyId, $employeeId, $date, $policy);
                } catch (ValidationException) {
                    continue;
                }
                if (in_array($resolved['day_kind'], ['holiday', 'weekly_off'], true)) {
                    $days[] = ['employee_id' => $employeeId, 'work_date' => $date];
                }
            }
        }

        return $days;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRow(string $employeeId, ?Employee $employee): array
    {
        return [
            'employee_id' => $employeeId,
            'employee_code' => $employee?->employee_code,
            'display_name' => $employee?->display_name,
            'expected' => 0,
            'processed' => 0,
            self::CLASS_PRESENT => 0,
            self::CLASS_INCOMPLETE => 0,
            self::CLASS_NON_WORKING => 0,
            self::CLASS_OTHER => 0,
            self::CLASS_LEAVE => 0,
            self::CLASS_HALF_LEAVE => 0,
            'leave_half_units' => 0,
            'half_leave_incomplete' => 0,
            'late_seconds' => 0,
            'corrected' => 0,
        ];
    }

    /**
     * Half-day units a class contributes to the payroll handoff.
     */
    public static function leaveHalfUnits(string $class): int
    {
        return match ($class) {
            self::CLASS_LEAVE => 2,
            self::CLASS_HALF_LEAVE => 1,
            default => 0,
        };
    }

    /**
     * Effective approved leave on a day whose current result is non-working,
     * for example after a schedule or calendar change. The day counts no leave
     * quantity. Review only; balances are never changed automatically.
     *
     * @param  array<string, array{units: int, leave_request_ids: list<string>, primary_leave_request_id: string}>  $effectiveLeave
     * @param  Collection<int, AttendanceDayResult>  $results
     * @return list<array<string, mixed>>
     */
    private function leaveScheduleMismatches(AttendancePolicy $policy, array $effectiveLeave, Collection $results): array
    {
        $current = $results->keyBy(fn (AttendanceDayResult $result): string => $result->employee_id.'|'.$result->work_date->toDateString());
        $mismatches = [];
        foreach ($effectiveLeave as $key => $leave) {
            $version = $current->get($key)?->currentVersion;
            if (! $version instanceof AttendanceDayResultVersion || ! in_array($version->day_kind, self::NON_WORKING_DAY_KINDS, true)) {
                continue;
            }
            [$employeeId, $workDate] = explode('|', $key);
            $mismatches[] = [
                'kind' => 'leave_on_non_working_day',
                'employee_id' => $employeeId,
                'work_date' => $workDate,
                'leave_request_id' => $leave['primary_leave_request_id'],
                'day_kind' => $version->day_kind,
                'status_code' => $version->status_code,
            ];
        }

        return $mismatches;
    }

    /**
     * @return list<array{id: string, employee_id: string, work_date: string}>
     */
    private function pendingCorrections(string $companyId, string $from, string $to): array
    {
        return AttendanceCorrection::query()
            ->where('company_id', $companyId)
            ->where('correction_state', 'submitted')
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->orderBy('work_date')
            ->get()
            ->map(fn (AttendanceCorrection $correction): array => [
                'id' => (string) $correction->id,
                'employee_id' => $correction->employee_id,
                'work_date' => $correction->work_date->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{employee_id: string, work_date: string, punch_sides: list<string>}>
     */
    private function missingPunchConflicts(string $companyId, string $from, string $to): array
    {
        $days = AttendanceMissingPunchRequest::query()
            ->where('company_id', $companyId)
            ->where('request_state', 'applied')
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->get()
            ->map(fn (AttendanceMissingPunchRequest $request): string => $request->employee_id.'|'.$request->work_date->toDateString())
            ->unique()
            ->sort()
            ->values();
        $processor = app(AttendanceDayProcessor::class);
        $conflicts = [];
        foreach ($days as $day) {
            [$employeeId, $workDate] = explode('|', $day);
            $sides = $processor->missingPunchConflicts($companyId, $employeeId, $workDate);
            if ($sides !== []) {
                $conflicts[] = ['employee_id' => $employeeId, 'work_date' => $workDate, 'punch_sides' => $sides];
            }
        }

        return $conflicts;
    }

    /**
     * @return list<array{id: string, employee_id: string, work_date: string, punch_side: string}>
     */
    private function pendingMissingPunchRequests(string $companyId, string $from, string $to): array
    {
        return AttendanceMissingPunchRequest::query()
            ->where('company_id', $companyId)
            ->where('request_state', 'submitted')
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->orderBy('work_date')
            ->get()
            ->map(fn (AttendanceMissingPunchRequest $request): array => [
                'id' => (string) $request->id,
                'employee_id' => $request->employee_id,
                'work_date' => $request->work_date->toDateString(),
                'punch_side' => $request->punch_side,
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, PunchEvent>
     */
    private function events(string $companyId, AttendancePolicy $policy, string $from, string $to): Collection
    {
        $zone = new \DateTimeZone($policy->timezone);

        return PunchEvent::query()
            ->where('company_id', $companyId)
            ->where('event_at', '>=', Carbon::parse($from.' 00:00:00', $zone)->utc())
            ->where('event_at', '<=', Carbon::parse($to.' 23:59:59', $zone)->utc())
            ->with('identity')
            ->orderBy('event_at')
            ->get();
    }

    /**
     * Punch days with no result on that date or the previous date, which a night shift could own.
     *
     * @param  Collection<int, PunchEvent>  $events
     * @param  array<string, bool>  $resultKeys
     * @return list<array{employee_id: string, work_date: string, event_count: int}>
     */
    private function unprocessedPunches(Collection $events, array $resultKeys, AttendancePolicy $policy): array
    {
        $zone = new \DateTimeZone($policy->timezone);
        $days = [];
        foreach ($events as $event) {
            $employeeId = $event->identity?->employee_id;
            if ($employeeId === null) {
                continue;
            }
            $local = $event->event_at->copy()->timezone($zone);
            $date = $local->toDateString();
            $previous = $local->copy()->subDay()->toDateString();
            if (isset($resultKeys[$employeeId.'|'.$date]) || isset($resultKeys[$employeeId.'|'.$previous])) {
                continue;
            }
            $key = $employeeId.'|'.$date;
            $days[$key] = [
                'employee_id' => $employeeId,
                'work_date' => $date,
                'event_count' => ($days[$key]['event_count'] ?? 0) + 1,
            ];
        }
        ksort($days);

        return array_values($days);
    }
}
