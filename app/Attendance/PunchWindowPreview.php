<?php

namespace App\Attendance;

use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\Shift;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATT-WINDOW-02B-2: read-only Attendance Punch Time Range preview for one
 * shift on one attendance date, optionally with an unsaved company default or
 * an unsaved Shift-Specific Punch Time. Ranges come from ShiftWindow::bounds,
 * the code attendance calculation uses, and coverage from the 02B-1 checks.
 *
 * The preview only reads: it issues no INSERT, UPDATE or DELETE, takes no
 * locks, never saves or mutates a model (proposals are unsaved copies) and
 * never recalculates attendance. A rolled-back transaction is an extra
 * safeguard only. Overlapping ranges are reported as WINDOW_OVERLAP; whether
 * a real punch is ambiguous needs punch evidence, which this preview does
 * not read.
 */
class PunchWindowPreview
{
    /** Offset from the attendance date => request field naming that date's shift. */
    public const NEIGHBOURS = [-2 => 'shift_two_days_before_id', -1 => 'previous_shift_id', 1 => 'next_shift_id', 2 => 'shift_two_days_after_id'];

    public function __construct(private PunchWindowDefaultRegistry $defaults, private ScheduleResolver $resolver) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(string $companyId, array $input): array
    {
        DB::beginTransaction();
        try {
            return $this->evaluate($companyId, $input);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function evaluate(string $companyId, array $input): array
    {
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
        if (! $policy instanceof AttendancePolicy) {
            throw ValidationException::withMessages(['company_id' => 'Create the attendance policy before previewing an Attendance Punch Time Range.']);
        }
        if ($policy->punch_selection === 'margin_first_and_last') {
            throw ValidationException::withMessages(['company_id' => 'This company calculates attendance from imported legacy roster windows, which always take precedence. Company and shift punch time ranges do not apply.']);
        }
        $zone = new \DateTimeZone($policy->timezone);
        $date = Carbon::createFromFormat('!Y-m-d', (string) $input['attendance_date']);
        $primary = $this->primaryVersion($companyId, $input, $date);
        $context = [
            'company_id' => $companyId,
            'zone' => $zone,
            'primary' => $primary,
            'by_version' => ! empty($input['shift_version_id']),
            'default' => $this->proposedDefault($input['proposed_company_default'] ?? null),
            'margins' => $this->proposedMargins($input['proposed_shift_specific_punch_time'] ?? null),
        ];
        $findings = [];

        $version = $this->effectiveVersion($context, $primary, $date);
        $range = $this->range($context, $date, $version);
        $this->coverageFindings($range, $version, $findings);
        if (ShiftWindow::hasMargins($version) && ($version->punch_before_start_minutes === null) !== ($version->punch_after_end_minutes === null)) {
            $findings[] = $this->finding('ONE_SIDED_SHIFT_PUNCH_TIME', 'warning', $version->punch_before_start_minutes === null
                ? 'Only minutes after the shift end are set, so punches before the shift starts at '.$this->clock($range['shift_start']).' are not accepted.'
                : 'Only minutes before the shift start are set, so punches after the shift ends at '.$this->clock($range['shift_end']).' are not accepted.');
        }
        // GAP-P1-PW-01: a range that runs into the next calendar day keeps those
        // early-morning punches on this (shift start) date; say so explicitly.
        $nextDay = Carbon::parse($date->toDateString().' 00:00:00', $zone)->addDay();
        if ($range['source'] === 'shift_specific_punch_time' && ! $version->crosses_midnight && $range['to']->greaterThanOrEqualTo($nextDay)) {
            $findings[] = $this->finding('LONG_AFTER_WINDOW', 'info', 'Punches are accepted until '.$this->moment($range['to']).', on the next calendar day. Those punches count for '.$date->toDateString().', the shift start date; a punch that also falls inside the next date\'s range is refused as ambiguous, never guessed.');
        }
        if (in_array($range['source'], ['whole_calendar_day', 'shift_hours_only'], true)) {
            $findings[] = $this->finding('NO_COMPANY_DEFAULT', 'info', $range['source'] === 'whole_calendar_day'
                ? 'No company Attendance Punch Time Range applies on this date, so the whole calendar day is used.'
                : 'No company Attendance Punch Time Range applies on this date, so only the shift hours are used for this overnight shift.');
        }

        [$neighbours, $adjacentCheck] = $this->neighbours($context, $input, $date, $range, $findings);
        if ($context['default'] !== null) {
            $this->defaultProposalFindings($context, $findings);
        }
        if ($context['margins'] !== null) {
            $this->marginProposalFindings($context, $version, $findings);
        }

        $severities = array_column($findings, 'severity');
        $verdict = in_array('conflict', $severities, true) ? 'CONFLICT' : (in_array('warning', $severities, true) ? 'WARNING' : 'PASS');

        return [
            'attendance_date' => $date->toDateString(),
            'shift' => [
                'shift_id' => $primary->shift_id,
                'shift_version_id' => $primary->id,
                'name' => $primary->shift?->name,
                'start' => substr((string) $primary->start_time, 0, 5),
                'end' => substr((string) $primary->end_time, 0, 5),
                'ends_next_day' => (bool) $primary->crosses_midnight,
                'applicable_from_date' => $primary->effective_from->toDateString(),
            ],
            'attendance_punch_time_range' => $this->rangeRow($range),
            'adjacent_check' => $adjacentCheck,
            'neighbours' => $neighbours,
            'verdict' => $verdict,
            'findings' => $findings,
            'uses_proposed_company_default' => $context['default'] !== null,
            'uses_proposed_shift_specific_punch_time' => $context['margins'] !== null,
            'notes' => [
                'This is the range for the shift on this date. An employee\'s actual day can differ because of roster days off, holidays, leave or imported legacy windows.',
                'Both ends of a range are inclusive. Overlaps are potential: a day is refused only when a recorded punch actually falls in both ranges.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function primaryVersion(string $companyId, array $input, Carbon $date): ShiftVersion
    {
        if (! empty($input['shift_version_id'])) {
            $version = ShiftVersion::query()->where('company_id', $companyId)->where('id', $input['shift_version_id'])->with('shift')->firstOrFail();
            $inForce = ! $version->effective_from->greaterThan($date) && ($version->effective_to === null || ! $version->effective_to->lessThan($date));
            if (! $inForce) {
                throw ValidationException::withMessages(['shift_version_id' => 'This shift version applies from '.$version->effective_from->toDateString().' to '.($version->effective_to?->toDateString() ?? 'open').', not on '.$date->toDateString().'.']);
            }

            return $version;
        }
        try {
            return $this->resolver->version($companyId, (string) $input['shift_id'], $date)->loadMissing('shift');
        } catch (ValidationException) {
            throw ValidationException::withMessages(['shift_id' => 'This shift has no version on '.$date->toDateString().'.']);
        }
    }

    /**
     * @param  array<string, mixed>|null  $proposal
     */
    private function proposedDefault(?array $proposal): ?AttendancePunchWindowDefault
    {
        if ($proposal === null) {
            return null;
        }
        $opens = $this->defaults->clock((string) $proposal['accept_punches_from']);
        $closes = $this->defaults->clock((string) $proposal['accept_punches_until']);
        $nextDay = (bool) $proposal['until_next_day'];
        $this->defaults->assertShape($opens, $closes, $nextDay, 'proposed_company_default.accept_punches_until');

        // An unsaved copy: never persisted, never attached to a saved row.
        return new AttendancePunchWindowDefault([
            'opens_at' => $opens,
            'closes_at' => $closes,
            'closes_next_day' => $nextDay,
            'effective_from' => (string) $proposal['applicable_from_date'],
            'effective_to' => $proposal['applicable_until_date'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $proposal
     * @return array{before: ?int, after: ?int, from: Carbon, until: ?Carbon}|null
     */
    private function proposedMargins(?array $proposal): ?array
    {
        if ($proposal === null) {
            return null;
        }

        return [
            'before' => isset($proposal['minutes_before_start']) ? (int) $proposal['minutes_before_start'] : null,
            'after' => isset($proposal['minutes_after_end']) ? (int) $proposal['minutes_after_end'] : null,
            'from' => Carbon::createFromFormat('!Y-m-d', (string) $proposal['applicable_from_date']),
            'until' => empty($proposal['applicable_until_date']) ? null : Carbon::createFromFormat('!Y-m-d', (string) $proposal['applicable_until_date']),
        ];
    }

    /**
     * The proposed default applies only within its own dates. As add() would,
     * an open-ended saved default that starts earlier is treated as closed the
     * day before the proposal, so after a dated proposal no default applies.
     *
     * @param  array<string, mixed>  $context
     */
    private function defaultFor(array $context, Carbon $date): ?AttendancePunchWindowDefault
    {
        $proposal = $context['default'];
        if ($proposal instanceof AttendancePunchWindowDefault && $this->within($date, $proposal->effective_from, $proposal->effective_to)) {
            return $proposal;
        }
        $saved = $this->defaults->forDate($context['company_id'], $date);
        if ($proposal instanceof AttendancePunchWindowDefault && $saved instanceof AttendancePunchWindowDefault
            && $saved->effective_to === null && $saved->effective_from->lessThan($proposal->effective_from)
            && $date->greaterThanOrEqualTo($proposal->effective_from)) {
            return null;
        }

        return $saved;
    }

    /**
     * The version used on a date, with the proposed Shift-Specific Punch Time
     * applied only to the intended shift (or version) on its applicable dates.
     * Saved models are never changed: a proposal works on an unsaved copy.
     *
     * @param  array<string, mixed>  $context
     */
    private function effectiveVersion(array $context, ShiftVersion $version, Carbon $date): ShiftVersion
    {
        $margins = $context['margins'];
        $intended = $context['by_version'] ? $version->id === $context['primary']->id : $version->shift_id === $context['primary']->shift_id;
        if ($margins === null || ! $intended || ! $this->within($date, $margins['from'], $margins['until'])) {
            return $version;
        }
        $copy = $version->replicate();
        $copy->punch_before_start_minutes = $margins['before'];
        $copy->punch_after_end_minutes = $margins['after'];
        $copy->setRelation('shift', $version->shift);

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{from: Carbon, to: Carbon, shift_start: Carbon, shift_end: Carbon, source: string, applicable_from_date: ?string, shift_name: ?string}
     */
    private function range(array $context, Carbon $date, ShiftVersion $version): array
    {
        $default = ShiftWindow::hasMargins($version) ? null : $this->defaultFor($context, $date);
        $bounds = ShiftWindow::bounds($date, $version, $context['zone'], $default);
        if (ShiftWindow::hasMargins($version)) {
            $source = 'shift_specific_punch_time';
            $applicable = $version->exists ? $version->effective_from->toDateString() : $context['margins']['from']->toDateString();
        } elseif ($default instanceof AttendancePunchWindowDefault) {
            $source = 'company_default';
            $applicable = Carbon::parse($default->effective_from)->toDateString();
        } else {
            $source = $version->crosses_midnight ? 'shift_hours_only' : 'whole_calendar_day';
            $applicable = null;
        }

        return $bounds + ['source' => $source, 'applicable_from_date' => $applicable, 'shift_name' => $version->shift?->name];
    }

    /**
     * Early-shift and late-shift coverage, measured with the same bounds.
     *
     * @param  array<string, mixed>  $range
     * @param  list<array<string, string>>  $findings
     */
    private function coverageFindings(array $range, ShiftVersion $version, array &$findings): void
    {
        if ($range['source'] !== 'company_default') {
            return;
        }
        $name = $version->shift?->name ?? 'This shift';
        if ($range['shift_start']->lessThan($range['from'])) {
            $findings[] = $this->finding('SHIFT_STARTS_BEFORE_RANGE', 'conflict', $name.' starts at '.$this->clock($range['shift_start']).', before punches are accepted ('.$this->clock($range['from']).'). Add a Shift-Specific Punch Time for this shift before using this range.');
        }
        if ($range['shift_end']->greaterThan($range['to'])) {
            $findings[] = $this->finding('SHIFT_ENDS_AFTER_RANGE', 'conflict', $name.' ends at '.$this->moment($range['shift_end']).', after punches stop being accepted ('.$this->moment($range['to']).'). Add a Shift-Specific Punch Time for this shift before using this range.');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $range
     * @param  list<array<string, string>>  $findings
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function neighbours(array $context, array $input, Carbon $date, array $range, array &$findings): array
    {
        $zone = $context['zone'];
        $dayStart = Carbon::parse($date->toDateString().' 00:00:00', $zone);
        // GAP-P1-PW-01: margins may reach 1439 minutes (window still < 24 h), so a
        // date d+2 range opens no earlier than d+2 00:00 plus the earliest
        // (start - before margin) of this company's shift versions or the
        // proposal. d+2 is needed only when this range reaches that moment.
        $earliestD2 = $dayStart->copy()->addDays(2)->addMinutes($this->earliestOpeningOffset($context));
        $required = [-1 => true, 1 => true, -2 => $range['from']->lessThan($dayStart), 2 => $range['to']->greaterThanOrEqualTo($earliestD2)];
        $rows = [];
        $missing = [];
        $provided = 0;
        foreach ([-2, -1, 1, 2] as $offset) {
            $field = self::NEIGHBOURS[$offset];
            $neighbourDate = $date->copy()->addDays($offset);
            $shiftId = $input[$field] ?? null;
            if (empty($shiftId)) {
                $rows[] = ['offset' => $offset, 'attendance_date' => $neighbourDate->toDateString(), 'status' => $required[$offset] ? 'not_provided' : 'not_needed'];
                if ($required[$offset]) {
                    $missing[] = $neighbourDate->toDateString();
                }

                continue;
            }
            if (! Shift::query()->where('company_id', $context['company_id'])->where('id', $shiftId)->exists()) {
                throw ValidationException::withMessages([$field => 'This shift does not belong to the active company.']);
            }
            $provided += $required[$offset] ? 1 : 0;
            try {
                $neighbourVersion = $this->effectiveVersion($context, $this->resolver->version($context['company_id'], (string) $shiftId, $neighbourDate)->loadMissing('shift'), $neighbourDate);
            } catch (ValidationException) {
                $rows[] = ['offset' => $offset, 'attendance_date' => $neighbourDate->toDateString(), 'status' => 'no_shift_version'];

                continue;
            }
            $other = $this->range($context, $neighbourDate, $neighbourVersion);
            $overlapFrom = $range['from']->max($other['from']);
            $overlapTo = $range['to']->min($other['to']);
            $overlaps = ! $overlapFrom->greaterThan($overlapTo);
            $rows[] = ['offset' => $offset, 'attendance_date' => $neighbourDate->toDateString(), 'status' => 'checked', 'shift_name' => $other['shift_name'], 'window_overlap' => $overlaps] + $this->rangeRow($other);
            if ($overlaps) {
                $findings[] = $this->finding('WINDOW_OVERLAP', 'warning', 'The punch time ranges of '.$date->format('j M').' ('.($range['shift_name'] ?? 'shift').') and '.$neighbourDate->format('j M').' ('.($other['shift_name'] ?? 'shift').') overlap from '.$this->moment($overlapFrom).' to '.$this->moment($overlapTo).'. A punch recorded in that period would be ambiguous, and those dates would not be calculated until the ranges are changed.');
            } elseif ($offset === -1 && $other['to']->copy()->addSecond()->lessThan($range['from'])) {
                $findings[] = $this->finding('UNCOVERED_GAP', 'info', 'Punches after '.$this->moment($other['to']).' and before '.$this->moment($range['from']).' are not accepted for any date.');
            } elseif ($offset === 1 && $range['to']->copy()->addSecond()->lessThan($other['from'])) {
                $findings[] = $this->finding('UNCOVERED_GAP', 'info', 'Punches after '.$this->moment($range['to']).' and before '.$this->moment($other['from']).' are not accepted for any date.');
            }
        }
        $requiredCount = count(array_filter($required));
        $status = $provided === $requiredCount ? 'complete' : ($provided === 0 ? 'not_checked' : 'partial');
        if ($missing !== []) {
            $findings[] = $this->finding('NEIGHBOURS_NOT_PROVIDED', 'info', 'Overlap with neighbouring dates was not checked for '.implode(', ', $missing).'. Choose the shifts on those dates to check them.');
        }

        return [$rows, $status];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, string>>  $findings
     */
    private function defaultProposalFindings(array $context, array &$findings): void
    {
        $proposal = $context['default'];
        $from = Carbon::parse($proposal->effective_from)->startOfDay();
        $until = $proposal->effective_to === null ? null : Carbon::parse($proposal->effective_to)->startOfDay();
        $closesPredecessor = false;
        $saved = AttendancePunchWindowDefault::query()->where('company_id', $context['company_id'])->orderBy('effective_from')->get();
        foreach ($saved as $existing) {
            $overlaps = ($until === null || ! $existing->effective_from->greaterThan($until)) && ($existing->effective_to === null || ! $existing->effective_to->lessThan($from));
            if (! $overlaps) {
                continue;
            }
            if ($existing->effective_to === null && $existing->effective_from->lessThan($from) && ! $closesPredecessor) {
                $closesPredecessor = true;

                continue;
            }
            $findings[] = $this->finding('DEFAULT_PERIOD_OVERLAP', 'conflict', 'This range overlaps the saved company range from '.$existing->effective_from->toDateString().' to '.($existing->effective_to?->toDateString() ?? 'open').'. Choose a later Applicable From Date.');
        }
        $this->finalizedFinding($context['company_id'], $from, $closesPredecessor ? null : $until, $findings);

        $margins = $context['margins'];
        $uncovered = $this->defaults->uncoveredVersions($context['company_id'], $from, $until, $proposal)
            ->reject(function (ShiftVersion $version) use ($context, $margins, $from, $until): bool {
                // A proposed Shift-Specific Punch Time for this shift covering the whole range exempts it.
                $intended = $context['by_version'] ? $version->id === $context['primary']->id : $version->shift_id === $context['primary']->shift_id;

                return $margins !== null && $intended && ! $margins['from']->greaterThan($from)
                    && ($margins['until'] === null || ($until !== null && ! $margins['until']->lessThan($until)));
            });
        if ($uncovered->isNotEmpty()) {
            $findings[] = $this->finding('UNCOVERED_SHIFTS', 'conflict', 'These shifts have no Shift-Specific Punch Time and do not fit inside this range: '.$uncovered->map(fn (ShiftVersion $version): string => $this->defaults->describeVersion($version))->implode('; ').'. Add a Shift-Specific Punch Time for each of them first.');
        }
    }

    /**
     * The same conditions addShiftVersion() enforces for a new version.
     *
     * @param  array<string, mixed>  $context
     * @param  list<array<string, string>>  $findings
     */
    /**
     * GAP-P1-PW-01: minutes from a date's 00:00 to the earliest moment any range
     * of that date can open (never later than 0: company default and no-margin
     * ranges open on their own date).
     *
     * @param  array<string, mixed>  $context
     */
    private function earliestOpeningOffset(array $context): int
    {
        $earliest = 0;
        $versions = ShiftVersion::query()->where('company_id', $context['company_id'])->whereNotNull('punch_before_start_minutes')->get(['start_time', 'punch_before_start_minutes']);
        foreach ($versions as $version) {
            $earliest = min($earliest, $this->minutesOfDay($version->start_time) - (int) $version->punch_before_start_minutes);
        }
        if ($context['margins'] !== null && $context['margins']['before'] !== null) {
            $earliest = min($earliest, $this->minutesOfDay($context['primary']->start_time) - (int) $context['margins']['before']);
        }

        return $earliest;
    }

    private function minutesOfDay(mixed $time): int
    {
        $text = $time instanceof \DateTimeInterface ? $time->format('H:i:s') : (string) $time;
        if (preg_match('/(\d{2}):(\d{2})(?::\d{2})?$/', $text, $match) !== 1) {
            return 0;
        }

        return (int) $match[1] * 60 + (int) $match[2];
    }

    private function marginProposalFindings(array $context, ShiftVersion $version, array &$findings): void
    {
        $margins = $context['margins'];
        $from = $margins['from'];
        $span = ShiftWindow::bounds($from, $version, $context['zone']);
        $duration = intdiv((int) $span['shift_start']->diffInSeconds($span['shift_end'], true), 60);
        if (($margins['before'] ?? 0) + ($margins['after'] ?? 0) + $duration >= 1440) {
            $findings[] = $this->finding('SHIFT_PUNCH_TIME_TOO_LONG', 'conflict', 'The shift hours plus both Shift-Specific Punch Time margins must be shorter than 24 hours, so the range cannot reach the next day\'s range.');
        }
        try {
            $current = $this->resolver->version($context['company_id'], $context['primary']->shift_id, $from);
        } catch (ValidationException) {
            $current = null;
        }
        if ($current instanceof ShiftVersion) {
            $closable = $current->effective_to === null && $current->effective_from->lessThan($from);
            if (! $closable) {
                $findings[] = $this->finding('SHIFT_VERSION_OVERLAP', 'conflict', 'A Shift-Specific Punch Time from '.$from->toDateString().' would overlap the shift version from '.$current->effective_from->toDateString().' to '.($current->effective_to?->toDateString() ?? 'open').'. Choose an Applicable From Date after '.$current->effective_from->toDateString().'.');
            }
            $lastCalculated = AttendanceDayResultVersion::query()
                ->where('company_id', $context['company_id'])
                ->where('shift_version_id', $current->id)
                ->whereDate('work_date', '>=', $from->toDateString())
                ->max('work_date');
            if ($lastCalculated !== null) {
                $findings[] = $this->finding('APPLICABLE_FROM_TOO_EARLY', 'conflict', 'Attendance is already calculated with the current shift version up to '.Carbon::parse($lastCalculated)->toDateString().'. Choose an Applicable From Date after that date.');
            }
        }
        $this->finalizedFinding($context['company_id'], $from, $margins['until'], $findings);
    }

    /**
     * @param  list<array<string, string>>  $findings
     */
    private function finalizedFinding(string $companyId, Carbon $from, ?Carbon $until, array &$findings): void
    {
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_end', '>=', $from->toDateString())
            ->when($until !== null, fn ($query) => $query->whereDate('period_start', '<=', $until->toDateString()))
            ->orderBy('period_start')
            ->first();
        if ($finalized instanceof AttendancePeriod) {
            $findings[] = $this->finding('IN_FINALIZED_PERIOD', 'conflict', 'The affected dates include the finalized attendance period '.$finalized->period_start->toDateString().' to '.$finalized->period_end->toDateString().'. Reopen it, or choose a later Applicable From Date.');
        }
    }

    /**
     * @param  array<string, mixed>  $range
     * @return array<string, mixed>
     */
    private function rangeRow(array $range): array
    {
        return [
            'accept_punches_from' => $range['from']->toIso8601String(),
            'accept_punches_until' => $range['to']->toIso8601String(),
            'source' => $range['source'],
            'applicable_from_date' => $range['applicable_from_date'],
            'boundaries_inclusive' => true,
        ];
    }

    private function within(Carbon $date, mixed $from, mixed $until): bool
    {
        $from = Carbon::parse($from)->startOfDay();
        $until = $until === null ? null : Carbon::parse($until)->startOfDay();

        return ! $date->lessThan($from) && ($until === null || ! $date->greaterThan($until));
    }

    /**
     * @return array{code: string, severity: string, message: string}
     */
    private function finding(string $code, string $severity, string $message): array
    {
        return ['code' => $code, 'severity' => $severity, 'message' => $message];
    }

    private function clock(Carbon $moment): string
    {
        return $moment->format('H:i');
    }

    private function moment(Carbon $moment): string
    {
        return $moment->format('j M H:i');
    }
}
