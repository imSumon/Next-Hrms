<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePunchAttribution;
use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\PunchEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * ATT-CALC-UAT-09 (P1-P3): audited punch attribution. A real electronic punch
 * that lies in the punch windows of two attendance dates refuses both dates;
 * an independently approved attribution records which one date it belongs to.
 *
 * - The candidate dates are always computed here from the current schedule,
 *   never taken from the request.
 * - The punch event is never changed; the employee comes from the punch's
 *   identity, inside the active company only.
 * - Approval is never automatic and never by the requester; decisions are
 *   final (database trigger) and an approved attribution is never replaced.
 * - Nothing is recalculated here: days without a result are picked up by the
 *   batch; days with a result become stale and need authorized recalculation.
 * - The other date's missing side is never filled from this punch (P3); it
 *   needs its own evidenced missing-punch request.
 */
class PunchAttributionRegistry
{
    public function __construct(private AttendanceDayProcessor $processor) {}

    /**
     * Read-only. Overlapping punches of the company's employees on dates in the
     * range, with both candidate dates and any open or approved attribution.
     *
     * @return list<array<string, mixed>>
     */
    public function overlaps(string $companyId, string $from, string $to): array
    {
        [$first, $last] = app(AttendanceSelection::class)->range($from, $to);
        $policy = $this->processor->policy($companyId);
        $zone = new \DateTimeZone($policy->timezone);

        return (new AttendanceEvaluationCache)->run(function () use ($companyId, $first, $last, $zone): array {
            $employeeIds = PunchEvent::query()
                ->join('punch_identities', function ($join): void {
                    $join->on('punch_identities.company_id', '=', 'punch_events.company_id')
                        ->on('punch_identities.id', '=', 'punch_events.punch_identity_id');
                })
                ->where('punch_events.company_id', $companyId)
                ->where('punch_events.event_at', '>=', Carbon::parse($first->toDateString().' 00:00:00', $zone)->subDay()->utc())
                ->where('punch_events.event_at', '<=', Carbon::parse($last->toDateString().' 23:59:59', $zone)->addDays(2)->utc())
                ->distinct()
                ->pluck('punch_identities.employee_id')
                ->all();
            $found = [];
            foreach ($employeeIds as $employeeId) {
                for ($day = $first->copy(); $day->lessThanOrEqualTo($last); $day->addDay()) {
                    try {
                        $shared = $this->processor->overlappingPunches($companyId, $employeeId, $day->toDateString());
                    } catch (ValidationException) {
                        continue;
                    }
                    foreach ($shared as ['event' => $event, 'other_date' => $otherDate]) {
                        $dates = [$day->toDateString(), $otherDate];
                        sort($dates);
                        $found[$event->id.'|'.$dates[0].'|'.$dates[1]] = ['event' => $event, 'employee_id' => $employeeId, 'dates' => $dates];
                    }
                }
            }
            ksort($found);
            $active = AttendancePunchAttribution::query()
                ->where('company_id', $companyId)
                ->whereIn('punch_event_id', array_values(array_unique(array_map(fn (array $row): string => $row['event']->id, $found))))
                ->whereIn('state', [AttendancePunchAttribution::SUBMITTED, AttendancePunchAttribution::APPROVED])
                ->with('requester:id,name')
                ->get()
                ->keyBy('punch_event_id');
            $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', array_unique(array_column($found, 'employee_id')))->get()->keyBy('id');

            return array_values(array_map(function (array $row) use ($active, $employees, $zone): array {
                $attribution = $active->get($row['event']->id);

                return [
                    'punch_event_id' => $row['event']->id,
                    'event_at' => $row['event']->event_at->copy()->timezone($zone)->toIso8601String(),
                    'employee_id' => $row['employee_id'],
                    'employee_code' => $employees->get($row['employee_id'])?->employee_code,
                    'display_name' => $employees->get($row['employee_id'])?->display_name,
                    'earlier_work_date' => $row['dates'][0],
                    'later_work_date' => $row['dates'][1],
                    'attribution' => $attribution === null ? null : $this->row($attribution),
                ];
            }, $found));
        });
    }

    public function submit(string $companyId, string $punchEventId, string $selectedWorkDate, string $reason, string $evidence): AttendancePunchAttribution
    {
        $actorId = $this->actorId();
        $reason = trim($reason);
        $evidence = trim($evidence);
        if ($reason === '' || $evidence === '') {
            throw ValidationException::withMessages(['reason' => 'A punch attribution needs a reason and supporting evidence.']);
        }
        [$event, $employeeId] = $this->punch($companyId, $punchEventId);
        $dates = $this->candidateDates($companyId, $employeeId, $event);
        if (! in_array($selectedWorkDate, $dates, true)) {
            throw ValidationException::withMessages([
                'selected_work_date' => 'The selected date must be one of the two attendance dates whose punch windows contain this punch: '.implode(' or ', $dates).'.',
            ]);
        }

        try {
            return DB::transaction(function () use ($companyId, $employeeId, $event, $dates, $selectedWorkDate, $reason, $evidence, $actorId): AttendancePunchAttribution {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                AttendanceLocks::employee($companyId, $employeeId);
                foreach ($dates as $date) {
                    app(AttendancePeriodRegistry::class)->assertWritable($companyId, $date);
                }
                $existing = AttendancePunchAttribution::query()
                    ->where('company_id', $companyId)
                    ->where('punch_event_id', $event->id)
                    ->whereIn('state', [AttendancePunchAttribution::SUBMITTED, AttendancePunchAttribution::APPROVED])
                    ->lockForUpdate()
                    ->first();
                if ($existing instanceof AttendancePunchAttribution) {
                    throw ValidationException::withMessages([
                        'punch_event_id' => $existing->state === AttendancePunchAttribution::APPROVED
                            ? 'This punch already has an approved attribution. Approved attributions are not replaced.'
                            : 'An attribution request for this punch is already waiting for review.',
                    ]);
                }
                $attribution = AttendancePunchAttribution::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'punch_event_id' => $event->id,
                    'earlier_work_date' => $dates[0],
                    'later_work_date' => $dates[1],
                    'selected_work_date' => $selectedWorkDate,
                    'state' => AttendancePunchAttribution::SUBMITTED,
                    'reason' => $reason,
                    'evidence' => $evidence,
                    'requested_by_user_id' => $actorId,
                    'requested_at' => now()->utc(),
                ]);
                $this->audit($companyId, $attribution, AuditEvent::ACTION_PUNCH_ATTRIBUTION_SUBMITTED, null, $this->row($attribution->fresh()), $reason);

                return $attribution;
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505') {
                throw ValidationException::withMessages(['punch_event_id' => 'This punch already has an open or approved attribution.']);
            }

            throw $exception;
        }
    }

    public function decide(string $companyId, string $attributionId, string $decision): AttendancePunchAttribution
    {
        $actorId = $this->actorId();
        if (! in_array($decision, [AttendancePunchAttribution::APPROVED, AttendancePunchAttribution::REJECTED], true)) {
            throw ValidationException::withMessages(['decision' => 'The decision must approve or reject the attribution.']);
        }
        $attribution = AttendancePunchAttribution::query()->where('company_id', $companyId)->where('id', $attributionId)->first();
        if (! $attribution instanceof AttendancePunchAttribution) {
            throw ValidationException::withMessages(['attribution_id' => 'There is no punch attribution with this id in the active company.']);
        }
        if ($attribution->requested_by_user_id === $actorId) {
            $this->audit($companyId, $attribution, AuditEvent::ACTION_PUNCH_ATTRIBUTION_SELF_REVIEW_REFUSED, null, ['decision' => $decision, 'acting_user_id' => $actorId]);
            throw ValidationException::withMessages(['attribution_id' => 'The requester cannot review their own punch attribution.']);
        }

        return DB::transaction(function () use ($companyId, $attributionId, $decision, $actorId): AttendancePunchAttribution {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $attribution = AttendancePunchAttribution::query()->where('company_id', $companyId)->where('id', $attributionId)->firstOrFail();
            AttendanceLocks::employee($companyId, $attribution->employee_id);
            $attribution = AttendancePunchAttribution::query()->where('company_id', $companyId)->where('id', $attributionId)->lockForUpdate()->firstOrFail();
            if ($attribution->state !== AttendancePunchAttribution::SUBMITTED) {
                throw ValidationException::withMessages(['attribution_id' => 'This punch attribution has already been decided. Decisions are final.']);
            }
            $dates = [$attribution->earlier_work_date->toDateString(), $attribution->later_work_date->toDateString()];
            foreach ($dates as $date) {
                app(AttendancePeriodRegistry::class)->assertWritable($companyId, $date);
            }
            if ($decision === AttendancePunchAttribution::APPROVED) {
                [$event, $employeeId] = $this->punch($companyId, $attribution->punch_event_id);
                if ($employeeId !== $attribution->employee_id || $this->candidateDates($companyId, $employeeId, $event) !== $dates) {
                    throw ValidationException::withMessages([
                        'attribution_id' => 'The punch windows or card mapping changed after this request was submitted. Reject it and submit a new request.',
                    ]);
                }
            }
            $previous = ['state' => $attribution->state];
            $attribution->state = $decision;
            $attribution->decided_by_user_id = $actorId;
            $attribution->decided_at = now()->utc();
            $attribution->save();
            $this->audit(
                $companyId,
                $attribution,
                $decision === AttendancePunchAttribution::APPROVED ? AuditEvent::ACTION_PUNCH_ATTRIBUTION_APPROVED : AuditEvent::ACTION_PUNCH_ATTRIBUTION_REJECTED,
                $previous,
                ['state' => $decision, 'selected_work_date' => $attribution->selected_work_date->toDateString(), 'decided_by_user_id' => $actorId],
            );

            return $attribution;
        });
    }

    /**
     * Submitted attributions touching the range; they block finalization.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(string $companyId, string $from, string $to): array
    {
        if (! Schema::hasTable('attendance_punch_attributions')) {
            // A database without the attribution table (not migrated) has no requests.
            return [];
        }

        return AttendancePunchAttribution::query()
            ->where('company_id', $companyId)
            ->where('state', AttendancePunchAttribution::SUBMITTED)
            ->where(fn ($query) => $query
                ->whereBetween('earlier_work_date', [$from, $to])
                ->orWhereBetween('later_work_date', [$from, $to]))
            ->orderBy('requested_at')
            ->with('requester:id,name')
            ->get()
            ->map(fn (AttendancePunchAttribution $attribution): array => $this->row($attribution))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function row(AttendancePunchAttribution $attribution): array
    {
        return [
            'id' => $attribution->id,
            'employee_id' => $attribution->employee_id,
            'punch_event_id' => $attribution->punch_event_id,
            'earlier_work_date' => $attribution->earlier_work_date?->toDateString(),
            'later_work_date' => $attribution->later_work_date?->toDateString(),
            'selected_work_date' => $attribution->selected_work_date?->toDateString(),
            'state' => $attribution->state,
            'reason' => $attribution->reason,
            'evidence' => $attribution->evidence,
            'requested_by_user_id' => $attribution->requested_by_user_id,
            // ATT-CALC-UAT-19: the requester's name only; no other user data.
            'requested_by_name' => $attribution->requester?->name,
            'requested_at' => $attribution->requested_at?->toIso8601String(),
            'decided_by_user_id' => $attribution->decided_by_user_id,
            'decided_at' => $attribution->decided_at?->toIso8601String(),
        ];
    }

    /**
     * The punch in the active company and the employee its identity maps to.
     *
     * @return array{0: PunchEvent, 1: string}
     */
    private function punch(string $companyId, string $punchEventId): array
    {
        $event = PunchEvent::query()->where('company_id', $companyId)->where('id', $punchEventId)->with('identity')->first();
        $employeeId = $event?->identity?->employee_id;
        if (! $event instanceof PunchEvent || ! is_string($employeeId) || $event->identity->company_id !== $companyId
            || ! Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->exists()) {
            throw ValidationException::withMessages(['punch_event_id' => 'The punch is not in the active company or has no employee mapping.']);
        }

        return [$event, $employeeId];
    }

    /**
     * The two attendance dates whose punch windows contain the punch, from the
     * current schedule. A window lies inside (d-1 00:00, d+2 00:00) (shorter
     * than 24 hours, margins up to 1439 minutes; GAP-P1-PW-01), so the
     * punch's local date and its neighbours are enough to examine.
     *
     * @return array{0: string, 1: string}
     */
    private function candidateDates(string $companyId, string $employeeId, PunchEvent $event): array
    {
        $zone = new \DateTimeZone($this->processor->policy($companyId)->timezone);
        $local = $event->event_at->copy()->timezone($zone)->startOfDay();
        $dates = [];
        foreach ([-1, 0, 1] as $offset) {
            $day = $local->copy()->addDays($offset)->toDateString();
            try {
                $shared = $this->processor->overlappingPunches($companyId, $employeeId, $day);
            } catch (ValidationException) {
                continue;
            }
            foreach ($shared as ['event' => $candidate, 'other_date' => $otherDate]) {
                if ($candidate->id === $event->id) {
                    $dates[$day] = true;
                    $dates[$otherDate] = true;
                }
            }
        }
        $dates = array_keys($dates);
        sort($dates);
        if (count($dates) !== 2) {
            throw ValidationException::withMessages([
                'punch_event_id' => count($dates) === 0
                    ? 'This punch does not lie in the punch windows of two attendance dates, so it needs no attribution.'
                    : 'This punch lies in the punch windows of more than two attendance dates. Attribution supports exactly two candidate dates.',
            ]);
        }

        return [$dates[0], $dates[1]];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, AttendancePunchAttribution $attribution, string $action, ?array $previous, array $new, ?string $reason = null): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_PUNCH_ATTRIBUTION, (string) $attribution->id, $action, $previous, $new, $reason);
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'A punch attribution requires the acting user.']);
        }

        return $actorId;
    }
}
