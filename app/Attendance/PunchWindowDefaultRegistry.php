<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\ShiftVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATT-WINDOW-02B-1 (POL-03, B1-B7): effective-dated company-default punch
 * windows. A shift version without margins uses the default in force on the
 * attendance date; margins override it; imported legacy roster windows win
 * over both, so a legacy-mode company cannot add a default.
 *
 * Adding a default never recalculates attendance and never touches raw
 * punches. Calculated days whose outcome would change are reported (impact,
 * confirmation required) and are later caught by the freshness check, which
 * blocks period finalization until they are recalculated.
 */
class PunchWindowDefaultRegistry
{
    public function __construct(private ScheduleChangeGuard $guard) {}

    /**
     * The default in force on one attendance date, or null.
     */
    public function forDate(string $companyId, Carbon $date): ?AttendancePunchWindowDefault
    {
        $load = fn (): ?AttendancePunchWindowDefault => AttendancePunchWindowDefault::query()
            ->where('company_id', $companyId)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->orderByDesc('effective_from')
            ->first();
        $cache = AttendanceEvaluationCache::active();

        return $cache === null ? $load() : $cache->remember('punch-window|'.$companyId.'|'.$date->toDateString(), $load);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $companyId): array
    {
        // History rows only: row() itself (also the audit payload) is unchanged.
        return AttendancePunchWindowDefault::query()
            ->where('company_id', $companyId)
            ->with('creator:id,name')
            ->orderBy('effective_from')
            ->get()
            ->map(fn (AttendancePunchWindowDefault $default): array => $this->row($default) + [
                'created_at' => $default->created_at?->toIso8601String(),
                'created_by_name' => trim((string) $default->creator?->name) === '' ? null : trim((string) $default->creator->name),
            ])
            ->values()
            ->all();
    }

    /**
     * Lock order: exclusive attendance-period lock, then the company row, then
     * the finalized-period guard, coverage, impact and confirmation, and the
     * write and audit last. The exclusive lock waits for in-flight attendance
     * writers (they hold it shared) and holds back new ones until commit.
     *
     * @param  array{opens_at: string, closes_at: string, closes_next_day: bool, effective_from: string, effective_to?: ?string}  $attributes
     * @return array{default: array<string, mixed>, impact: list<array<string, mixed>>, warnings: list<string>}
     */
    public function add(string $companyId, array $attributes, bool $confirmImpact): array
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'A punch-window change requires the acting user.']);
        }
        $opens = $this->clock((string) $attributes['opens_at']);
        $closes = $this->clock((string) $attributes['closes_at']);
        $nextDay = (bool) $attributes['closes_next_day'];
        $from = Carbon::createFromFormat('!Y-m-d', (string) $attributes['effective_from']);
        $to = ($attributes['effective_to'] ?? null) === null ? null : Carbon::createFromFormat('!Y-m-d', (string) $attributes['effective_to']);
        $this->assertShape($opens, $closes, $nextDay);
        if ($to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The default must end on or after its first day.']);
        }

        try {
            return DB::transaction(function () use ($companyId, $opens, $closes, $nextDay, $from, $to, $confirmImpact, $actorId): array {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");
                AttendanceLocks::periodsExclusive($companyId);
                $company = Company::query()->whereKey($companyId)->lockForUpdate()->first();
                if (! $company instanceof Company) {
                    throw ValidationException::withMessages(['company_id' => 'The active company does not exist.']);
                }
                $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
                if (! $policy instanceof AttendancePolicy) {
                    throw ValidationException::withMessages(['company_id' => 'Create the attendance policy before setting a default punch window.']);
                }
                if ($policy->punch_selection === 'margin_first_and_last') {
                    throw ValidationException::withMessages([
                        'company_id' => 'This company calculates attendance from imported legacy roster windows, which always take precedence. A company default punch window would never apply.',
                    ]);
                }

                $toClose = null;
                $existing = AttendancePunchWindowDefault::query()->where('company_id', $companyId)->orderBy('effective_from')->lockForUpdate()->get();
                foreach ($existing as $default) {
                    if (! $this->overlaps($default, $from, $to)) {
                        continue;
                    }
                    $closable = $default->effective_to === null && $default->effective_from->lessThan($from) && $toClose === null;
                    if (! $closable) {
                        throw ValidationException::withMessages([
                            'effective_from' => 'This default overlaps the default from '.$default->effective_from->toDateString().' to '.($default->effective_to?->toDateString() ?? 'open').'.',
                        ]);
                    }
                    $toClose = $default;
                }
                // Closing an open-ended predecessor also changes every date after a dated successor ends.
                $affectedTo = $toClose instanceof AttendancePunchWindowDefault ? null : $to;
                $this->guard->assertNotFinalized($companyId, $from, $affectedTo);

                $candidate = new AttendancePunchWindowDefault(['opens_at' => $opens, 'closes_at' => $closes, 'closes_next_day' => $nextDay]);
                $uncovered = $this->uncovered($companyId, $from, $to, $candidate);
                if ($uncovered !== []) {
                    throw ValidationException::withMessages([
                        'opens_at' => 'These shift versions have no punch margins and do not fit inside the window '.$this->describe($candidate).': '.implode('; ', $uncovered).'. For each, first add a shift version with punch margins starting on or before '.$from->toDateString().', then add this default.',
                    ]);
                }

                $impact = $this->impact($companyId, $from, $affectedTo);
                $this->guard->assertConfirmed($impact, $confirmImpact);

                if ($toClose instanceof AttendancePunchWindowDefault) {
                    $toClose->effective_to = $from->copy()->subDay();
                    $toClose->save();
                    $this->audit($companyId, $toClose->id, AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ENDED, ['effective_to' => null], ['effective_to' => $toClose->effective_to->toDateString()]);
                }
                $default = AttendancePunchWindowDefault::query()->create([
                    'company_id' => $companyId,
                    'opens_at' => $opens,
                    'closes_at' => $closes,
                    'closes_next_day' => $nextDay,
                    'effective_from' => $from->toDateString(),
                    'effective_to' => $to?->toDateString(),
                    'created_by_user_id' => $actorId,
                ]);
                $this->audit($companyId, $default->id, AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ADDED, null, $this->row($default->fresh()));

                return ['default' => $this->row($default->fresh()), 'impact' => $impact, 'warnings' => $this->oneSidedMarginWarnings($companyId, $from, $to)];
            });
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
            if (in_array($sqlState, ['23505', '23P01', '40001', '40P01', '55P03'], true)) {
                throw ValidationException::withMessages([
                    'effective_from' => 'The punch-window defaults changed at the same time. Reload and try again.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * B4: a new shift version without margins must fit inside every default
     * whose period overlaps its own. Callers hold the shared period lock, so a
     * concurrent default change (exclusive) is fully before or after this check.
     */
    public function assertCovers(string $companyId, ShiftVersion $version, Carbon $from, ?Carbon $to): void
    {
        if (ShiftWindow::hasMargins($version)) {
            return;
        }
        $defaults = AttendancePunchWindowDefault::query()
            ->where('company_id', $companyId)
            ->when($to !== null, fn ($query) => $query->whereDate('effective_from', '<=', $to->toDateString()))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->orderBy('effective_from')
            ->get();
        foreach ($defaults as $default) {
            if (! ShiftWindow::coversSpan($version, $default)) {
                throw ValidationException::withMessages([
                    'start_time' => 'This shift version has no punch margins and does not fit inside the company default punch window '.$this->describe($default).' in force from '.$default->effective_from->toDateString().'. Set punch margins on this version.',
                ]);
            }
        }
    }

    /**
     * The window shape rule, also enforced by the database: a window closing the
     * next day closes earlier than it opens; a same-day window closes later.
     */
    public function assertShape(string $opens, string $closes, bool $nextDay, string $field = 'closes_at'): void
    {
        if ($nextDay ? $closes >= $opens : $closes <= $opens) {
            throw ValidationException::withMessages([
                $field => $nextDay
                    ? 'A window that closes the next day must close earlier than it opens, so it stays shorter than 24 hours and never meets the next day\'s window.'
                    : 'A same-day window must close after it opens. Mark it as closing the next day if it ends after midnight.',
            ]);
        }
    }

    /**
     * B4: shift versions without margins in the range whose span the default does not cover.
     *
     * @return \Illuminate\Support\Collection<int, ShiftVersion>
     */
    public function uncoveredVersions(string $companyId, Carbon $from, ?Carbon $to, AttendancePunchWindowDefault $default)
    {
        return $this->versionsInRange($companyId, $from, $to)
            ->filter(fn (ShiftVersion $version): bool => ! ShiftWindow::hasMargins($version) && ! ShiftWindow::coversSpan($version, $default))
            ->values();
    }

    /**
     * @return list<string>
     */
    private function uncovered(string $companyId, Carbon $from, ?Carbon $to, AttendancePunchWindowDefault $default): array
    {
        return $this->uncoveredVersions($companyId, $from, $to, $default)
            ->map(fn (ShiftVersion $version): string => $this->describeVersion($version))
            ->values()
            ->all();
    }

    /**
     * R4: with only one margin set, the other side of the window is the exact
     * shift boundary.
     *
     * @return list<string>
     */
    private function oneSidedMarginWarnings(string $companyId, Carbon $from, ?Carbon $to): array
    {
        return $this->versionsInRange($companyId, $from, $to)
            ->filter(fn (ShiftVersion $version): bool => ($version->punch_before_start_minutes === null) !== ($version->punch_after_end_minutes === null))
            ->map(fn (ShiftVersion $version): string => $this->describeVersion($version).' has only a '.($version->punch_before_start_minutes === null ? 'after' : 'before').' margin, so its window '.($version->punch_before_start_minutes === null ? 'opens exactly at the shift start' : 'closes exactly at the shift end').' and does not use this default.')
            ->values()
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ShiftVersion>
     */
    private function versionsInRange(string $companyId, Carbon $from, ?Carbon $to)
    {
        return ShiftVersion::query()
            ->where('company_id', $companyId)
            ->when($to !== null, fn ($query) => $query->whereDate('effective_from', '<=', $to->toDateString()))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->with('shift')
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
    }

    /**
     * Calculated days in the affected range whose shift version has no
     * margins: only those can change when the default changes.
     *
     * @return list<array{employee_id: string, work_date: string, generation_kind: ?string}>
     */
    private function impact(string $companyId, Carbon $from, ?Carbon $to): array
    {
        return AttendanceDayResult::query()
            ->from('attendance_day_results as r')
            ->join('attendance_day_result_versions as v', 'v.id', '=', 'r.current_version_id')
            ->join('shift_versions as s', 's.id', '=', 'v.shift_version_id')
            // employees.id is the primary key, so this join never duplicates a result row.
            ->leftJoin('employees as e', fn ($join) => $join->on('e.id', '=', 'r.employee_id')->on('e.company_id', '=', 'r.company_id'))
            ->where('r.company_id', $companyId)
            ->whereNull('s.punch_before_start_minutes')
            ->whereNull('s.punch_after_end_minutes')
            ->whereNull('v.roster_source_day_id')
            ->whereDate('r.work_date', '>=', $from->toDateString())
            ->when($to !== null, fn ($query) => $query->whereDate('r.work_date', '<=', $to->toDateString()))
            ->orderBy('r.work_date')
            ->orderBy('r.employee_id')
            ->get(['r.employee_id', 'r.work_date', 'v.generation_kind', 'e.employee_code', 'e.display_name'])
            ->map(fn ($row): array => [
                'employee_id' => (string) $row->employee_id,
                'work_date' => Carbon::parse($row->work_date)->toDateString(),
                'generation_kind' => $row->generation_kind,
                'employee_code' => $row->employee_code,
                'display_name' => $row->display_name,
            ])
            ->values()
            ->all();
    }

    private function overlaps(AttendancePunchWindowDefault $default, Carbon $from, ?Carbon $to): bool
    {
        $startsBeforeNewEnds = $to === null || ! $default->effective_from->greaterThan($to);
        $endsAfterNewStarts = $default->effective_to === null || ! $default->effective_to->lessThan($from);

        return $startsBeforeNewEnds && $endsAfterNewStarts;
    }

    /**
     * @return array<string, mixed>
     */
    public function row(AttendancePunchWindowDefault $default): array
    {
        return [
            'id' => $default->id,
            'opens_at' => $this->clock((string) $default->opens_at),
            'closes_at' => $this->clock((string) $default->closes_at),
            'closes_next_day' => (bool) $default->closes_next_day,
            'effective_from' => $default->effective_from?->toDateString(),
            'effective_to' => $default->effective_to?->toDateString(),
            'created_by_user_id' => $default->created_by_user_id,
        ];
    }

    private function describe(AttendancePunchWindowDefault $default): string
    {
        return substr($this->clock((string) $default->opens_at), 0, 5).'–'.substr($this->clock((string) $default->closes_at), 0, 5).($default->closes_next_day ? ' (next day)' : '');
    }

    public function describeVersion(ShiftVersion $version): string
    {
        return ($version->shift?->name ?? 'Shift').' '.substr((string) $version->start_time, 0, 5).'–'.substr((string) $version->end_time, 0, 5).($version->crosses_midnight ? ' (next day)' : '').' from '.$version->effective_from->toDateString();
    }

    public function clock(string $time): string
    {
        $time = trim($time);
        if (preg_match('/^(\d{2}:\d{2})(:\d{2})?/', $time, $match) !== 1) {
            throw ValidationException::withMessages(['opens_at' => 'The window times must be written as HH:MM or HH:MM:SS.']);
        }

        return $match[1].($match[2] ?? ':00');
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $companyId, string $subjectId, string $action, ?array $previous, ?array $new): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_PUNCH_WINDOW_DEFAULT, $subjectId, $action, $previous, $new);
    }
}
