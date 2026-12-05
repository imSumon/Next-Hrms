<?php

namespace App\Attendance;

use App\Employees\EmploymentEligibility;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceMissingPunchRequest;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchAttribution;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\RosterSourceDay;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AttendanceDayProcessor
{
    /**
     * Calculate one day result from the company policy, the winning shift candidate,
     * the stored punch events, and any approved missing-punch time. Earlier versions
     * and raw punches stay in place.
     */
    public function calculate(string $companyId, string $employeeId, string $workDate, ?string $expectedVersionId = null): AttendanceDayResultVersion
    {
        return $this->run($companyId, $employeeId, $workDate, 'calculated', $expectedVersionId);
    }

    /**
     * Create the first result for a day; refused when the day already has one.
     */
    public function calculateInitial(string $companyId, string $employeeId, string $workDate): AttendanceDayResultVersion
    {
        return $this->run($companyId, $employeeId, $workDate, 'calculated', null, true);
    }

    /**
     * Evaluate the day exactly as calculate() would, without writing anything.
     *
     * @return array<string, mixed>
     */
    public function preview(string $companyId, string $employeeId, string $workDate): array
    {
        $policy = $this->policy($companyId);
        $this->assertEmployee($companyId, $employeeId);

        return $this->evaluate($companyId, $employeeId, $this->workDate($workDate), $policy)['values'];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function matches(AttendanceDayResultVersion $current, array $values): bool
    {
        return $this->sameCalculation($current, $values);
    }

    public function calculateForMissingPunch(string $companyId, string $employeeId, string $workDate): AttendanceDayResultVersion
    {
        return $this->run($companyId, $employeeId, $workDate, 'missing_punch');
    }

    /**
     * The span in which a punch, or an approved missing-punch time, counts for the
     * day. On a half-day leave day it is narrowed to the worked portion.
     *
     * @return array{from: Carbon, to: Carbon}
     */
    public function window(string $companyId, string $employeeId, string $workDate): array
    {
        $policy = $this->policy($companyId);
        $this->assertEmployee($companyId, $employeeId);
        $date = $this->workDate($workDate);
        // ATT-FIX-01B (H8): a missing-punch time cannot be requested outside employment.
        $this->assertEmployed($companyId, $employeeId, $date);
        $plan = $this->plan($companyId, $employeeId, $date, $policy);
        $window = ['from' => $plan['from'], 'to' => $plan['to']];
        $leave = $plan['off'] ? null : app(AttendanceLeaveRules::class)->approvedLeave($companyId, $employeeId, $date);
        if ($leave === null || ! in_array($leave['portion'], ['first_half', 'second_half'], true) || $plan['source'] instanceof RosterSourceDay) {
            return $window;
        }
        try {
            $portion = app(AttendanceLeaveRules::class)->workedPortion($plan['shift_version'], $plan['shift_start'], $plan['shift_end'], $leave['portion']);
        } catch (ValidationException) {
            return $window;
        }

        return ['from' => $window['from']->max($portion['collect_from']), 'to' => $window['to']->min($portion['collect_to'])];
    }

    /**
     * Sides where an approved missing-punch time now meets a recorded punch. The
     * day cannot be recalculated until someone decides which one counts.
     *
     * @return list<string>
     */
    public function missingPunchConflicts(string $companyId, string $employeeId, string $workDate): array
    {
        $requests = AttendanceMissingPunchRequest::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $workDate)
            ->where('request_state', 'applied')
            ->get();
        if ($requests->isEmpty()) {
            return [];
        }
        $policy = $this->policy($companyId);
        try {
            $date = $this->workDate($workDate);
            $plan = $this->plan($companyId, $employeeId, $date, $policy);
            [$events] = $this->attributedEvents($companyId, $employeeId, $date, $this->events($companyId, $employeeId, $plan['from'], $plan['to']));
            $leave = $plan['off'] ? null : app(AttendanceLeaveRules::class)->approvedLeave($companyId, $employeeId, $date);
            if ($leave !== null && in_array($leave['portion'], ['first_half', 'second_half'], true) && ! $plan['source'] instanceof RosterSourceDay) {
                $portion = app(AttendanceLeaveRules::class)->workedPortion($plan['shift_version'], $plan['shift_start'], $plan['shift_end'], $leave['portion']);
                $events = $this->workedEvents($events, $portion);
                $requests = $requests->filter(fn (AttendanceMissingPunchRequest $request): bool => $request->requested_event_at->greaterThanOrEqualTo($portion['collect_from']) && $request->requested_event_at->lessThanOrEqualTo($portion['collect_to']));
            }
        } catch (ValidationException) {
            return [];
        }
        // ATT-CALC-LOGIC-04: the same selection as the calculation. An unclassified punch
        // records no side, so it never conflicts with an approved time.
        $classified = $leave === null && $this->singlePunchApplies($policy, $plan) ? $this->classifySingle($plan, $events) : null;
        $selected = $classified ?? $this->select($events);

        return $requests->pluck('punch_side')->unique()->filter(fn (string $side): bool => $selected[$side] !== null)->values()->all();
    }

    public function policy(string $companyId): AttendancePolicy
    {
        $cache = AttendanceEvaluationCache::active();

        return $cache === null
            ? $this->loadPolicy($companyId)
            : $cache->remember('policy|'.$companyId, fn (): AttendancePolicy => $this->loadPolicy($companyId));
    }

    private function loadPolicy(string $companyId): AttendancePolicy
    {
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
        if (! $policy instanceof AttendancePolicy) {
            throw ValidationException::withMessages([
                'company_id' => 'This company has no attendance policy.',
            ]);
        }

        return $policy;
    }

    /**
     * Supersede an approved correction with a new calculated version that
     * applies the current leave state. The correction stays in the history.
     *
     * @param  array{user_id: string, reason: string}  $resolution
     */
    public function supersedeCorrection(string $companyId, string $employeeId, string $workDate, array $resolution): AttendanceDayResultVersion
    {
        return $this->run($companyId, $employeeId, $workDate, 'correction_superseded', null, false, $resolution);
    }

    /**
     * Evaluation, comparison, saving and leave-impact resolution run in one
     * transaction under the per-employee lock, so a concurrent leave approval or
     * cancellation either is seen by this calculation or flags its result.
     *
     * @param  array{user_id: string, reason: string}|null  $resolution
     */
    private function run(string $companyId, string $employeeId, string $workDate, string $generationKind, ?string $expectedVersionId = null, bool $initialOnly = false, ?array $resolution = null): AttendanceDayResultVersion
    {
        $actorId = $this->actorId();
        $policy = $this->policy($companyId);
        $this->assertEmployee($companyId, $employeeId);
        $date = $this->workDate($workDate);

        return DB::transaction(function () use ($companyId, $employeeId, $date, $policy, $actorId, $generationKind, $expectedVersionId, $initialOnly, $resolution): AttendanceDayResultVersion {
            AttendanceLocks::employee($companyId, $employeeId);
            app(AttendancePeriodRegistry::class)->assertWritable($companyId, $date->toDateString());
            $evaluated = $this->evaluate($companyId, $employeeId, $date, $policy);
            $version = $this->persist($companyId, $employeeId, $date, $evaluated['selected'], $evaluated['values'], $actorId, $generationKind, $expectedVersionId, $initialOnly);
            app(LeaveImpactRegistry::class)->resolveAfterCalculation($companyId, $employeeId, $date, $version, $resolution);

            return $version;
        });
    }

    /**
     * @return array{values: array<string, mixed>, selected: array{in: ?PunchEvent, out: ?PunchEvent, in_at: ?Carbon, out_at: ?Carbon, in_request: ?AttendanceMissingPunchRequest, out_request: ?AttendanceMissingPunchRequest}}
     */
    private function evaluate(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy): array
    {
        $this->assertEmployed($companyId, $employeeId, $date);
        $plan = $this->plan($companyId, $employeeId, $date, $policy);
        // ATT-CALC-UAT-09: an approved attribution keeps a shared punch on its selected date only.
        [$events, $attributedHere] = $this->attributedEvents($companyId, $employeeId, $date, $this->events($companyId, $employeeId, $plan['from'], $plan['to']));
        $this->assertUnambiguous($companyId, $employeeId, $date, $policy, $plan, $events, $attributedHere);
        // PUNCH-CONF-002 (revised): near-duplicates are suppressed for this calculation only,
        // after the ambiguity check on all raw punches; the raw events stay unchanged.
        [$events, $ignored] = $this->suppressNearDuplicates($events, (int) ($policy->getAttribute('duplicate_punch_seconds') ?? 0));
        $leave = $plan['off'] ? null : app(AttendanceLeaveRules::class)->approvedLeave($companyId, $employeeId, $date);
        if ($leave !== null) {
            return $this->withIgnored($this->evaluateLeave($companyId, $employeeId, $date, $policy, $plan, $events, $leave), $ignored);
        }
        // ATT-CALC-LOGIC-04: a lone punch on a working day is classified by its position in
        // the scheduled shift when the company uses by_shift_position. Non-working days and
        // legacy roster windows keep the existing selection; leave days returned above (D4).
        $classified = $this->singlePunchApplies($policy, $plan) ? $this->classifySingle($plan, $events) : null;
        $selected = $this->effective($companyId, $employeeId, $date, $classified ?? $this->select($events), $plan);
        $incomplete = $selected['in_at'] === null || $selected['out_at'] === null;
        if ($plan['off']) {
            $status = $policy->nonWorkingStatus((string) $plan['day_kind'], $selected['in_at'] !== null);
            if ($status === null) {
                throw ValidationException::withMessages([
                    'source_day_code' => 'The company policy has no status for a non-working day.',
                ]);
            }
            $measurement = ['late_seconds' => null, 'early_seconds' => null];
            $incomplete = false;
        } elseif ($plan['source'] instanceof RosterSourceDay) {
            $evaluated = $this->evaluateWindow($policy, $plan['source'], $plan, $selected);
            $status = $evaluated['status'];
            $measurement = ['late_seconds' => $evaluated['late_seconds'], 'early_seconds' => $evaluated['early_seconds']];
        } else {
            $measurement = [
                'late_seconds' => $this->lateSeconds($policy, $plan['shift_start'], $selected['in_at']),
                'early_seconds' => $this->earlySeconds($policy, $plan['shift_end'], $selected['out_at']),
            ];
            $status = $incomplete ? $policy->incomplete_status_code : $policy->present_status_code;
        }

        return $this->withIgnored([
            'selected' => $selected,
            'values' => [
                'shift_version_id' => $plan['shift_version']->id,
                'status_code' => $status,
                'incomplete' => $incomplete,
                'late_seconds' => $measurement['late_seconds'],
                'early_seconds' => $measurement['early_seconds'],
                'selected_in_event_id' => $selected['in']?->id,
                'selected_out_event_id' => $selected['out']?->id,
                'roster_source_day_id' => $plan['source']?->id,
                'override_in_request_id' => $selected['in_request']?->id,
                'override_out_request_id' => $selected['out_request']?->id,
                'day_kind' => $plan['day_kind'] ?? null,
                'overridden_calendar_day_kind' => $plan['overridden_calendar_day_kind'] ?? null,
                'leave_request_id' => null,
                'leave_portion' => null,
                'unclassified_event_id' => $selected['unclassified']?->id,
                'single_punch_basis' => $selected['basis'],
            ],
        ], $ignored);
    }

    /**
     * PUNCH-CONF-002 (revised, PO 2026-12-05): deterministic near-duplicate grouping.
     * Punches are taken in (event_at, id) order. A group starts at its first punch
     * and takes every following punch at most $seconds after that first punch (the
     * window is anchored, so a group never chains beyond $seconds). Representatives:
     * with one group, its earliest punch (the day becomes a single punch); with more
     * groups, the earliest punch of every group except the last, whose latest punch
     * is kept, so first/last selection is unchanged. Every other punch is ignored
     * for this calculation only and listed as evidence. $seconds = 0 disables it.
     *
     * @param  Collection<int, PunchEvent>  $events
     * @return array{0: Collection<int, PunchEvent>, 1: list<string>}
     */
    private function suppressNearDuplicates(Collection $events, int $seconds): array
    {
        if ($seconds <= 0 || $events->count() < 2) {
            return [$events, []];
        }
        $groups = [];
        foreach ($events->values() as $event) {
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last][0]->event_at->diffInSeconds($event->event_at, true) <= $seconds) {
                $groups[$last][] = $event;
            } else {
                $groups[] = [$event];
            }
        }
        $kept = [];
        $ignored = [];
        foreach ($groups as $index => $group) {
            $representative = count($groups) > 1 && $index === count($groups) - 1 ? $group[count($group) - 1] : $group[0];
            $kept[] = $representative;
            foreach ($group as $event) {
                if ($event->id !== $representative->id) {
                    $ignored[] = (string) $event->id;
                }
            }
        }

        return [collect($kept)->values(), $ignored];
    }

    /**
     * @param  array{values: array<string, mixed>, selected: array<string, mixed>}  $evaluated
     * @param  list<string>  $ignored
     * @return array{values: array<string, mixed>, selected: array<string, mixed>}
     */
    private function withIgnored(array $evaluated, array $ignored): array
    {
        $evaluated['values']['ignored_duplicate_event_ids'] = $ignored === [] ? null : $ignored;

        return $evaluated;
    }

    /**
     * Approved leave on a working day. Full-day leave, and a combined day of two
     * half-day requests, win over punches, which stay selected for review.
     * Half-day leave measures only the worked portion against its own boundary;
     * punches and approved missing-punch times inside the leave half are not used.
     *
     * @param  array<string, mixed>  $plan
     * @param  Collection<int, PunchEvent>  $events
     * @param  array{leave_request_id: string, leave_type_id: string, portion: string, second_half_leave_request_id?: string}  $leave
     * @return array{values: array<string, mixed>, selected: array<string, mixed>}
     */
    private function evaluateLeave(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy, array $plan, Collection $events, array $leave): array
    {
        $rules = app(AttendanceLeaveRules::class);
        $status = $leave['portion'] === 'combined'
            ? $rules->combinedStatusCode($policy)
            : $rules->statusCode($companyId, $leave['leave_type_id'], $leave['portion']);
        if (in_array($leave['portion'], ['full', 'combined'], true)) {
            $selected = $this->effective($companyId, $employeeId, $date, $this->select($events), $plan);
            $incomplete = false;
            $measurement = ['late_seconds' => null, 'early_seconds' => null];
        } else {
            if ($plan['source'] instanceof RosterSourceDay) {
                throw ValidationException::withMessages([
                    'leave' => 'Half-day leave is not supported in the legacy roster-window mode: the legacy system defines no worked-half rule. Record full-day leave or calculate this day by correction.',
                ]);
            }
            $portion = $rules->workedPortion($plan['shift_version'], $plan['shift_start'], $plan['shift_end'], $leave['portion']);
            $selected = $this->effective($companyId, $employeeId, $date, $this->select($this->workedEvents($events, $portion)), $plan, $portion);
            $incomplete = $selected['in_at'] === null || $selected['out_at'] === null;
            $measurement = [
                'late_seconds' => $this->lateSeconds($policy, $portion['start'], $selected['in_at']),
                'early_seconds' => $this->earlySeconds($policy, $portion['end'], $selected['out_at']),
            ];
        }

        $values = [
            'shift_version_id' => $plan['shift_version']->id,
            'status_code' => $status,
            'incomplete' => $incomplete,
            'late_seconds' => $measurement['late_seconds'],
            'early_seconds' => $measurement['early_seconds'],
            'selected_in_event_id' => $selected['in']?->id,
            'selected_out_event_id' => $selected['out']?->id,
            'roster_source_day_id' => $plan['source']?->id,
            'override_in_request_id' => $selected['in_request']?->id,
            'override_out_request_id' => $selected['out_request']?->id,
            'day_kind' => $plan['day_kind'] ?? null,
            'overridden_calendar_day_kind' => $plan['overridden_calendar_day_kind'] ?? null,
            'leave_request_id' => $leave['leave_request_id'],
            'leave_portion' => $leave['portion'],
            // D4: approved leave keeps the existing selection; no single-punch classification.
            'unclassified_event_id' => null,
            'single_punch_basis' => null,
        ];
        if (isset($leave['second_half_leave_request_id'])) {
            $values['second_half_leave_request_id'] = $leave['second_half_leave_request_id'];
        }

        return ['selected' => $selected, 'values' => $values];
    }

    /**
     * @param  Collection<int, PunchEvent>  $events
     * @param  array{collect_from: Carbon, collect_to: Carbon}  $portion
     * @return Collection<int, PunchEvent>
     */
    private function workedEvents(Collection $events, array $portion): Collection
    {
        return $events->filter(fn (PunchEvent $event): bool => $event->event_at->greaterThanOrEqualTo($portion['collect_from']) && $event->event_at->lessThanOrEqualTo($portion['collect_to']))->values();
    }

    /**
     * Resolve the shift, the punch span, and the shift boundaries for the day. The
     * margin mode takes all of them from the roster day window.
     *
     * @return array{shift_version: ShiftVersion, from: Carbon, to: Carbon, shift_start: Carbon, shift_end: Carbon, source: ?RosterSourceDay, off: bool}
     */
    private function plan(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy): array
    {
        $legacyWindows = $policy->punch_selection === 'margin_first_and_last';
        $resolved = app(ScheduleResolver::class)->resolve($companyId, $employeeId, $date, $policy, ! $legacyWindows);
        $shiftVersion = $resolved['version'];
        $zone = $this->zone($policy->timezone);
        if (! $legacyWindows) {
            return ShiftWindow::bounds($date, $shiftVersion, $zone, app(PunchWindowDefaultRegistry::class)->forDate($companyId, $date)) + ['shift_version' => $shiftVersion, 'source' => null, 'off' => $resolved['off'], 'day_kind' => $resolved['day_kind'], 'overridden_calendar_day_kind' => $resolved['overridden_calendar_day_kind'] ?? null];
        }
        $sources = RosterSourceDay::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date->toDateString())
            ->get();
        if ($sources->count() !== 1) {
            throw ValidationException::withMessages([
                'work_date' => $sources->isEmpty()
                    ? 'This date has no roster day window.'
                    : 'This date has more than one roster day window.',
            ]);
        }
        $source = $sources->first();
        if ($shiftVersion->shift_id !== $source->shift_id) {
            throw ValidationException::withMessages([
                'shift_id' => 'The roster day window and the winning shift do not match.',
            ]);
        }

        return [
            'shift_version' => $shiftVersion,
            'from' => $source->window_starts_at->copy()->timezone($zone),
            'to' => $source->window_ends_at->copy()->timezone($zone),
            'shift_start' => $source->shift_starts_at->copy()->timezone($zone),
            'shift_end' => $source->shift_ends_at->copy()->timezone($zone),
            'source' => $source,
            'off' => false,
            'day_kind' => null,
        ];
    }

    /**
     * ATT-WINDOW-02A (POL-06): a stored punch that lies inside this date's window
     * and inside the window of another attendance date is ambiguous. The day is
     * refused rather than guessed; raw punches are never changed. Windows that
     * overlap without a stored punch in the shared span are not refused. Both
     * window boundaries are inclusive, so a punch on a shared boundary is
     * ambiguous.
     *
     * Shift-based windows (default, roster, and the reference shift of a day
     * off) are checked at -2, -1, +1 and +2 days: every such window of date d
     * lies inside (d-1 00:00, d+2 00:00) because a window, margins included, is
     * shorter than 24 hours and starts from a shift start on d (GAP-P1-PW-01:
     * margins up to 1439 minutes keep this bound; a company default window lies
     * inside [d 00:00, d+2 00:00)), so a date three or more days away
     * can never share a punch. Imported legacy roster windows have no length
     * limit, so they are found by actual overlap with this window.
     *
     * ATT-CALC-UAT-09: a punch whose approved attribution selects this date is
     * not refused; one approved for its other candidate date has already been
     * left out of $events. Unresolved overlaps refuse exactly as before.
     *
     * @param  array{shift_version: ShiftVersion, from: Carbon, to: Carbon, source: ?RosterSourceDay}  $plan
     * @param  Collection<int, PunchEvent>  $events
     * @param  array<string, true>  $attributedHere
     */
    private function assertUnambiguous(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy, array $plan, Collection $events, array $attributedHere = []): void
    {
        $zone = $this->zone($policy->timezone);
        foreach ($this->sharedPunches($companyId, $employeeId, $date, $policy, $plan, $events) as ['event' => $shared, 'other_date' => $otherDate]) {
            if (isset($attributedHere[$shared->id])) {
                continue;
            }
            throw ValidationException::withMessages([
                'punch_window' => 'The punch at '.$shared->event_at->copy()->timezone($zone)->format('Y-m-d H:i:s').' falls inside the punch windows of both '.$date->toDateString().' and '.$otherDate.'. A punch cannot count for two attendance dates, so neither date is calculated until the shift, roster or punch window is changed so that each punch belongs to one date. The punch itself is kept unchanged.',
            ]);
        }
    }

    /**
     * ATT-CALC-UAT-09: every punch of this date that also lies in another
     * date's punch window, in the order the ambiguity check examines them
     * (neighbour windows at -1, +1, -2, +2, or overlapping legacy windows).
     *
     * @param  array{shift_version: ShiftVersion, from: Carbon, to: Carbon, source: ?RosterSourceDay}  $plan
     * @param  Collection<int, PunchEvent>  $events
     * @return list<array{event: PunchEvent, other_date: string}>
     */
    private function sharedPunches(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy, array $plan, Collection $events): array
    {
        if ($events->isEmpty()) {
            return [];
        }
        $zone = $this->zone($policy->timezone);
        $windows = [];
        if ($plan['source'] instanceof RosterSourceDay) {
            $overlapping = RosterSourceDay::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', '!=', $date->toDateString())
                ->where('window_starts_at', '<=', $plan['to']->copy()->utc())
                ->where('window_ends_at', '>=', $plan['from']->copy()->utc())
                ->orderBy('work_date')
                ->get();
            foreach ($overlapping as $other) {
                $windows[] = ['date' => $other->work_date->toDateString(), 'from' => $other->window_starts_at, 'to' => $other->window_ends_at];
            }
        } else {
            foreach ([-1, 1, -2, 2] as $offset) {
                $neighbour = $date->copy()->addDays($offset);
                try {
                    $resolved = app(ScheduleResolver::class)->resolve($companyId, $employeeId, $neighbour, $policy);
                } catch (ValidationException) {
                    // A neighbour without a schedule cannot be calculated, so it cannot use the punch.
                    continue;
                }
                $bounds = ShiftWindow::bounds($neighbour, $resolved['version'], $zone, app(PunchWindowDefaultRegistry::class)->forDate($companyId, $neighbour));
                $windows[] = ['date' => $neighbour->toDateString(), 'from' => $bounds['from'], 'to' => $bounds['to']];
            }
        }
        $shared = [];
        foreach ($windows as $other) {
            foreach ($events as $event) {
                if ($event->event_at->greaterThanOrEqualTo($other['from']) && $event->event_at->lessThanOrEqualTo($other['to'])) {
                    $shared[] = ['event' => $event, 'other_date' => $other['date']];
                }
            }
        }

        return $shared;
    }

    /**
     * ATT-CALC-UAT-09: read-only. The punches of one employee-day that also lie
     * in another date's punch window, ignoring attributions (the raw overlap).
     * Throws when the day cannot be planned (for example, no schedule).
     *
     * @return list<array{event: PunchEvent, other_date: string}>
     */
    public function overlappingPunches(string $companyId, string $employeeId, string $workDate): array
    {
        $policy = $this->policy($companyId);
        $this->assertEmployee($companyId, $employeeId);
        $date = $this->workDate($workDate);
        $plan = $this->plan($companyId, $employeeId, $date, $policy);

        return $this->sharedPunches($companyId, $employeeId, $date, $policy, $plan, $this->events($companyId, $employeeId, $plan['from'], $plan['to']));
    }

    /**
     * ATT-CALC-UAT-09: applies approved punch attributions to one date's punches.
     * A punch approved for its other candidate date is left out here; one
     * approved for this date is returned in the second element so the
     * ambiguity check accepts it. Attributions never change a punch. A
     * database without the attribution table (not migrated) has none.
     *
     * @param  Collection<int, PunchEvent>  $events
     * @return array{0: Collection<int, PunchEvent>, 1: array<string, true>}
     */
    private function attributedEvents(string $companyId, string $employeeId, Carbon $date, Collection $events): array
    {
        if ($events->isEmpty() || ! self::attributionsAvailable()) {
            return [$events, []];
        }
        $day = $date->toDateString();
        $here = [];
        $elsewhere = [];
        $approved = AttendancePunchAttribution::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('state', AttendancePunchAttribution::APPROVED)
            ->whereIn('punch_event_id', $events->pluck('id')->all())
            ->get();
        foreach ($approved as $attribution) {
            $selected = $attribution->selected_work_date->toDateString();
            if ($selected === $day) {
                $here[$attribution->punch_event_id] = true;
            } elseif (in_array($day, [$attribution->earlier_work_date->toDateString(), $attribution->later_work_date->toDateString()], true)) {
                $elsewhere[$attribution->punch_event_id] = true;
            }
        }

        return [$events->reject(fn (PunchEvent $event): bool => isset($elsewhere[$event->id]))->values(), $here];
    }

    private static ?bool $attributionsAvailable = null;

    private static function attributionsAvailable(): bool
    {
        return self::$attributionsAvailable ??= Schema::hasTable('attendance_punch_attributions');
    }

    /**
     * Fill a missing side from the latest approved missing-punch request. The
     * selected raw punch ids are kept as recorded. On a half-day leave day an
     * approved time outside the worked portion is not used; the request stays
     * stored as evidence. ATT-CALC-LOGIC-04: an unclassified single punch is
     * resolved only by an approved time on the other side (resolveUnclassified).
     *
     * @param  array{in: ?PunchEvent, out: ?PunchEvent, unclassified?: ?PunchEvent, basis?: ?string}  $selected
     * @param  array{from: Carbon, to: Carbon}  $plan
     * @param  array{collect_from: Carbon, collect_to: Carbon}|null  $worked
     * @return array{in: ?PunchEvent, out: ?PunchEvent, in_at: ?Carbon, out_at: ?Carbon, in_request: ?AttendanceMissingPunchRequest, out_request: ?AttendanceMissingPunchRequest, unclassified: ?PunchEvent, basis: ?string}
     */
    private function effective(string $companyId, string $employeeId, Carbon $date, array $selected, array $plan, ?array $worked = null): array
    {
        $result = [
            'in' => $selected['in'],
            'out' => $selected['out'],
            'in_at' => $selected['in']?->event_at,
            'out_at' => $selected['out']?->event_at,
            'in_request' => null,
            'out_request' => null,
            // ATT-CALC-LOGIC-04: single-punch evidence; null outside by_shift_position.
            'unclassified' => $selected['unclassified'] ?? null,
            'basis' => $selected['basis'] ?? null,
        ];
        $applied = AttendanceMissingPunchRequest::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date->toDateString())
            ->where('request_state', 'applied')
            ->orderBy('decided_at')
            ->orderBy('id')
            ->get();
        if ($worked !== null) {
            $applied = $applied->filter(fn (AttendanceMissingPunchRequest $request): bool => $request->requested_event_at->greaterThanOrEqualTo($worked['collect_from']) && $request->requested_event_at->lessThanOrEqualTo($worked['collect_to']))->values();
        }
        foreach (['in', 'out'] as $side) {
            $request = $applied->where('punch_side', $side)->last();
            if (! $request instanceof AttendanceMissingPunchRequest) {
                continue;
            }
            if ($result[$side] !== null) {
                throw ValidationException::withMessages([
                    'punch_side' => 'An approved missing-punch time and a recorded '.$side.' punch now both exist for this day. Which one counts is not decided.',
                ]);
            }
            $at = $request->requested_event_at;
            if ($at->lessThan($plan['from']) || $at->greaterThan($plan['to'])) {
                throw ValidationException::withMessages([
                    'requested_event_at' => 'The approved missing-punch time is outside the punch window for this day.',
                ]);
            }
            $result[$side.'_at'] = $at;
            $result[$side.'_request'] = $request;
        }
        $result = $this->resolveUnclassified($result);
        if ($result['in_at'] !== null && $result['out_at'] !== null && $result['out_at']->lessThanOrEqualTo($result['in_at'])) {
            throw ValidationException::withMessages([
                'requested_event_at' => 'The out time must be after the in time.',
            ]);
        }

        return $result;
    }

    /**
     * Classify a roster-window day: the last punch must fall between shift end and
     * the out margin, and the first punch must fall between the in margin and the
     * absent-after limit.
     *
     * @param  array{from: Carbon, to: Carbon, shift_start: Carbon, shift_end: Carbon}  $plan
     * @param  array{in_at: ?Carbon, out_at: ?Carbon}  $selected
     * @return array{status: ?string, late_seconds: ?int, early_seconds: ?int}
     */
    private function evaluateWindow(AttendancePolicy $policy, RosterSourceDay $source, array $plan, array $selected): array
    {
        $dayCode = $source->source_day_code;
        $nonWorking = $policy->non_working_day_code !== null && $dayCode === $policy->non_working_day_code;
        if (! $nonWorking && ($policy->working_day_code === null || $dayCode !== $policy->working_day_code)) {
            throw ValidationException::withMessages([
                'source_day_code' => 'The company policy has no attendance rule for this roster day code.',
            ]);
        }
        if ($nonWorking && ($policy->non_working_status_code === null || $policy->non_working_attended_status_code === null)) {
            throw ValidationException::withMessages([
                'source_day_code' => 'The company policy has no status for a non-working roster day.',
            ]);
        }
        $absentStatus = $nonWorking ? $policy->non_working_status_code : $policy->incomplete_status_code;
        $attendedStatus = $nonWorking ? $policy->non_working_attended_status_code : $policy->present_status_code;
        if ($source->always_present) {
            return ['status' => $nonWorking ? $absentStatus : $attendedStatus, 'late_seconds' => null, 'early_seconds' => null];
        }
        $in = $selected['in_at'];
        $out = $selected['out_at'];
        $leftInWindow = $out !== null && $out->greaterThanOrEqualTo($plan['shift_end']) && $out->lessThanOrEqualTo($plan['to']);
        $arrivedInWindow = $in !== null && $in->greaterThanOrEqualTo($plan['from']) && $in->lessThanOrEqualTo($source->absent_after_at);
        if (! $leftInWindow || ! $arrivedInWindow) {
            return ['status' => $absentStatus, 'late_seconds' => null, 'early_seconds' => null];
        }

        return [
            'status' => $attendedStatus,
            'late_seconds' => $this->lateSeconds($policy, $plan['shift_start'], $in),
            'early_seconds' => $this->earlySeconds($policy, $plan['shift_end'], $out),
        ];
    }

    private function zone(string $timezone): \DateTimeZone
    {
        try {
            return new \DateTimeZone($timezone);
        } catch (\Exception) {
            throw ValidationException::withMessages([
                'timezone' => 'The attendance policy timezone is not recognized.',
            ]);
        }
    }

    /**
     * @param  array{in: ?PunchEvent, out: ?PunchEvent, in_at: ?Carbon, out_at: ?Carbon, in_request: ?AttendanceMissingPunchRequest, out_request: ?AttendanceMissingPunchRequest}  $selected
     * @param  array<string, mixed>  $values
     */
    private function persist(string $companyId, string $employeeId, Carbon $date, array $selected, array $values, string $actorId, string $generationKind, ?string $expectedVersionId, bool $initialOnly): AttendanceDayResultVersion
    {
        $status = $values['status_code'];
        $incomplete = $values['incomplete'];

        return DB::transaction(function () use ($companyId, $employeeId, $date, $selected, $values, $status, $incomplete, $actorId, $generationKind, $expectedVersionId, $initialOnly): AttendanceDayResultVersion {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $pointer = AttendanceDayResult::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $date->toDateString())
                ->lockForUpdate()
                ->first();
            if ($initialOnly && $pointer !== null) {
                throw ValidationException::withMessages([
                    'work_date' => 'This day already has a calculated result.',
                ]);
            }
            if ($expectedVersionId !== null && $pointer?->current_version_id !== $expectedVersionId) {
                throw ValidationException::withMessages([
                    'work_date' => 'The day result changed after the recalculation preview.',
                ]);
            }
            $current = $pointer instanceof AttendanceDayResult
                ? AttendanceDayResultVersion::query()->find($pointer->current_version_id)
                : null;
            $currentIsCorrection = $current instanceof AttendanceDayResultVersion && $current->generation_kind === 'correction';
            if ($generationKind === 'correction_superseded' && ! $currentIsCorrection) {
                throw ValidationException::withMessages([
                    'work_date' => 'Supersede Correction applies only when an approved correction is the current result.',
                ]);
            }
            if ($currentIsCorrection && $generationKind !== 'correction_superseded') {
                throw ValidationException::withMessages([
                    'work_date' => 'This day has an approved correction. Recalculation would replace it.',
                ]);
            }
            if ($current instanceof AttendanceDayResultVersion && $generationKind !== 'correction_superseded' && $this->sameCalculation($current, $values)) {
                return $current;
            }
            // ATT-CALC-LOGIC-04: the single-punch columns are written only when set (both
            // default to NULL), so a database without them keeps calculating every other day.
            $stored = array_filter($values, fn ($value, string $key): bool => $value !== null || ! in_array($key, ['unclassified_event_id', 'single_punch_basis'], true), ARRAY_FILTER_USE_BOTH);
            $version = AttendanceDayResultVersion::query()->create($stored + [
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'work_date' => $date->toDateString(),
                'override_in_at' => $selected['in_request'] === null ? null : $selected['in_at']?->copy()->utc(),
                'override_out_at' => $selected['out_request'] === null ? null : $selected['out_at']?->copy()->utc(),
                'generation_kind' => $generationKind,
                'correction_id' => null,
                'previous_version_id' => $pointer?->current_version_id,
                'calculated_at' => now()->utc(),
            ]);
            if ($pointer === null) {
                AttendanceDayResult::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'work_date' => $date->toDateString(),
                    'current_version_id' => $version->id,
                ]);
            } else {
                $pointer->current_version_id = $version->id;
                $pointer->save();
            }
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_day_result_version',
                (string) $version->id,
                match ($generationKind) {
                    'missing_punch' => 'attendance_day_missing_punch_applied',
                    'correction_superseded' => 'attendance_day_correction_superseded',
                    default => 'attendance_day_calculated',
                },
                $pointer === null ? null : ['current_version_id' => $version->previous_version_id],
                [
                    'employee_id' => $employeeId,
                    'work_date' => $date->toDateString(),
                    'acting_user_id' => $actorId,
                    'status_code' => $status,
                    'incomplete' => $incomplete,
                ] + (($values['ignored_duplicate_event_ids'] ?? null) === null ? [] : [
                    // PUNCH-CONF-002: raw punches treated as near-duplicates in this calculation.
                    'ignored_duplicate_event_ids' => $values['ignored_duplicate_event_ids'],
                ]) + (($values['single_punch_basis'] ?? null) === null ? [] : [
                    // ATT-CALC-LOGIC-04: how the lone punch's side was decided, and the unresolved punch if any.
                    'single_punch_basis' => $values['single_punch_basis'],
                    'unclassified_event_id' => $values['unclassified_event_id'] ?? null,
                ]),
            );

            return $version;
        });
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages([
                'acting_user_id' => 'Attendance calculation requires the acting user.',
            ]);
        }

        return $actorId;
    }

    /**
     * ATT-FIX-01B (H8): no attendance result outside the employee's employment dates
     * (calculation, preview, recalculation, missing-punch application and freshness all
     * evaluate through here). ATT-FIX-01B2: undetermined eligibility (no recorded episode)
     * is refused as well; the period report lists such employees as a closing blocker.
     */
    private function assertEmployed(string $companyId, string $employeeId, Carbon $date): void
    {
        $eligible = app(EmploymentEligibility::class)->eligibleOn($companyId, $employeeId, $date->toDateString());
        if ($eligible === null) {
            // ATT-FIX-01B2: no recorded employment episode, so eligibility is undetermined.
            throw ValidationException::withMessages(['employee_id' => EmploymentEligibility::UNDETERMINED]);
        }
        if ($eligible === false) {
            throw ValidationException::withMessages(['work_date' => EmploymentEligibility::NOT_EMPLOYED]);
        }
    }

    private function assertEmployee(string $companyId, string $employeeId): void
    {
        $cache = AttendanceEvaluationCache::active();
        $key = 'employee|'.$companyId.'|'.$employeeId;
        if ($cache !== null && $cache->remember($key, fn (): bool => Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->exists())) {
            return;
        }
        if ($cache !== null) {
            // A missing employee is never cached as valid; forget the negative result.
            $cache->forgetPrefix($key);
        }
        $exists = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->exists();
        if (! $exists) {
            throw ValidationException::withMessages([
                'employee_id' => 'The employee is not in this company.',
            ]);
        }
    }

    private function workDate(string $workDate): Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
            throw ValidationException::withMessages([
                'work_date' => 'The work date must be a calendar date.',
            ]);
        }

        return Carbon::createFromFormat('Y-m-d', $workDate)->startOfDay();
    }

    /**
     * @return Collection<int, PunchEvent>
     */
    private function events(string $companyId, string $employeeId, Carbon $from, Carbon $to): Collection
    {
        return PunchEvent::query()
            ->where('company_id', $companyId)
            ->whereHas('identity', function ($query) use ($employeeId): void {
                $query->where('employee_id', $employeeId);
            })
            ->where('event_at', '>=', $from->copy()->utc())
            ->where('event_at', '<=', $to->copy()->utc())
            ->orderBy('event_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, PunchEvent>  $events
     * @return array{in: ?PunchEvent, out: ?PunchEvent}
     */
    private function select(Collection $events): array
    {
        if ($events->isEmpty()) {
            return ['in' => null, 'out' => null];
        }
        if ($events->count() === 1) {
            return ['in' => $events->first(), 'out' => null];
        }

        return ['in' => $events->first(), 'out' => $events->last()];
    }

    /**
     * ATT-CALC-LOGIC-04: an unclassified punch takes a side only from an
     * independently approved missing-punch time on the other side, and only in
     * chronological order: an approved IN strictly before the punch makes it the
     * OUT; an approved OUT strictly after it makes it the IN. Equal or reversed
     * times are refused. Without an approved time it stays unclassified.
     *
     * @param  array{in: ?PunchEvent, out: ?PunchEvent, in_at: ?Carbon, out_at: ?Carbon, in_request: ?AttendanceMissingPunchRequest, out_request: ?AttendanceMissingPunchRequest, unclassified: ?PunchEvent, basis: ?string}  $result
     * @return array{in: ?PunchEvent, out: ?PunchEvent, in_at: ?Carbon, out_at: ?Carbon, in_request: ?AttendanceMissingPunchRequest, out_request: ?AttendanceMissingPunchRequest, unclassified: ?PunchEvent, basis: ?string}
     */
    private function resolveUnclassified(array $result): array
    {
        $punch = $result['unclassified'];
        if (! $punch instanceof PunchEvent || ($result['in_request'] === null && $result['out_request'] === null)) {
            return $result;
        }
        if ($result['in_request'] !== null && $result['out_request'] !== null) {
            throw ValidationException::withMessages([
                'punch_side' => 'Approved in and out times both exist while the single punch of this day is unclassified. Which one the punch replaces is not decided.',
            ]);
        }
        $side = $result['in_request'] !== null ? 'in' : 'out';
        $inOrder = $side === 'in' ? $result['in_at']->lessThan($punch->event_at) : $result['out_at']->greaterThan($punch->event_at);
        if (! $inOrder) {
            throw ValidationException::withMessages([
                'requested_event_at' => $side === 'in'
                    ? 'The approved in time must be before the unclassified punch.'
                    : 'The approved out time must be after the unclassified punch.',
            ]);
        }
        $other = $side === 'in' ? 'out' : 'in';
        $result[$other] = $punch;
        $result[$other.'_at'] = $punch->event_at;
        $result['unclassified'] = null;
        $result['basis'] = $side === 'in' ? 'out_by_approved_in' : 'in_by_approved_out';

        return $result;
    }

    /**
     * ATT-CALC-LOGIC-04: whether single-punch classification may apply to this
     * planned day: the company uses by_shift_position, the day is a working day,
     * and it is not an imported legacy roster window. Leave days never reach it
     * (D4). A database without the policy column behaves as treat_as_in.
     *
     * @param  array{source: ?RosterSourceDay, off: bool}  $plan
     */
    private function singlePunchApplies(AttendancePolicy $policy, array $plan): bool
    {
        return $policy->getAttribute('single_punch_rule') === AttendancePolicy::SINGLE_PUNCH_BY_SHIFT_POSITION
            && ! $plan['off']
            && ! $plan['source'] instanceof RosterSourceDay;
    }

    /**
     * ATT-CALC-LOGIC-04 (D3): classify exactly one punch by its position in the
     * scheduled shift, measured in absolute seconds from the scheduled start S
     * to the scheduled end E (the next day for an overnight shift). With
     * D = E - S and x = punch - S: 3x < D is an inferred IN, 3x > 2D an inferred
     * OUT, and anything from one third to two thirds inclusive stays
     * unclassified for review. A punch before S (inside the punch window) is
     * therefore IN and one after E is OUT. A shift without a positive span
     * leaves the punch unclassified. Null when the day has no punch or more
     * than one: those keep the existing first-and-last selection. The punch
     * itself is never changed and no time is invented.
     *
     * @param  array{shift_start: Carbon, shift_end: Carbon}  $plan
     * @param  Collection<int, PunchEvent>  $events
     * @return array{in: ?PunchEvent, out: ?PunchEvent, unclassified: ?PunchEvent, basis: string}|null
     */
    private function classifySingle(array $plan, Collection $events): ?array
    {
        if ($events->count() !== 1) {
            return null;
        }
        $punch = $events->first();
        $start = $plan['shift_start']->getTimestamp();
        $span = $plan['shift_end']->getTimestamp() - $start;
        $offset = $punch->event_at->getTimestamp() - $start;
        if ($span > 0 && 3 * $offset < $span) {
            return ['in' => $punch, 'out' => null, 'unclassified' => null, 'basis' => 'position_in'];
        }
        if ($span > 0 && 3 * $offset > 2 * $span) {
            return ['in' => null, 'out' => $punch, 'unclassified' => null, 'basis' => 'position_out'];
        }

        return ['in' => null, 'out' => null, 'unclassified' => $punch, 'basis' => 'unclassified'];
    }

    private function lateSeconds(AttendancePolicy $policy, Carbon $shiftStart, ?Carbon $in): ?int
    {
        if ($policy->grace_seconds === null || $policy->late_measured_from === null || $in === null) {
            return null;
        }
        $arrived = $in->copy()->timezone($shiftStart->timezone);
        $graceEnd = $shiftStart->copy()->addSeconds($policy->grace_seconds);
        if ($arrived->lessThanOrEqualTo($graceEnd)) {
            return 0;
        }
        $basis = $policy->late_measured_from === 'grace_end' ? $graceEnd : $shiftStart;

        return $arrived->getTimestamp() - $basis->getTimestamp();
    }

    private function earlySeconds(AttendancePolicy $policy, Carbon $shiftEnd, ?Carbon $out): ?int
    {
        if ($policy->early_threshold_seconds === null || $out === null) {
            return null;
        }
        $left = $out->copy()->timezone($shiftEnd->timezone);
        $limit = $shiftEnd->copy()->subSeconds($policy->early_threshold_seconds);
        if ($left->greaterThanOrEqualTo($limit)) {
            return 0;
        }

        return $shiftEnd->getTimestamp() - $left->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function sameCalculation(AttendanceDayResultVersion $current, array $values): bool
    {
        foreach ($values as $key => $value) {
            if ($current->getAttribute($key) !== $value) {
                return false;
            }
        }

        return true;
    }
}
