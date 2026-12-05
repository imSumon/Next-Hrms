<?php

namespace App\Attendance;

use AppmployeesmploymentEligibility;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\CompanyMembership;
use App\Employees\EmploymentEligibility;
use App\Models\Employee;
use App\Models\RosterMonth;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Date-specific roster entries with a Draft to Published lifecycle and a
 * month-level lock. A draft never drives attendance or self-service. Legacy
 * imported rows (roster_state NULL) and published rows are never overwritten.
 * Publishing is a schedule publication, not attendance or payroll approval.
 */
class RosterRegistry
{
    public const PER_PAGE = 25;

    public function __construct(private ScheduleChangeGuard $guard, private ScheduleResolver $resolver) {}

    /**
     * @param  list<array{employee_id: string, work_date: string, kind: string, shift_id?: ?string}>  $entries
     * @return array{saved: list<array<string, mixed>>, skipped: list<array{employee_id: string, work_date: string, reason: string}>}
     */
    public function saveDrafts(string $companyId, array $entries): array
    {
        $dates = array_values(array_unique(array_column($entries, 'work_date')));
        $this->guard->assertMonthsOpen($companyId, $dates, 'entries');

        return DB::transaction(function () use ($companyId, $entries, $dates): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $employeeIds = array_values(array_unique(array_column($entries, 'employee_id')));
            sort($employeeIds);
            $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->pluck('id')->flip();
            if ($employees->count() !== count($employeeIds)) {
                throw ValidationException::withMessages(['entries' => 'Every employee must belong to the active company.']);
            }
            // ATT-FIX-03 (H8-F2): no roster entry (shift or off) outside employment. The whole batch is
            // refused, like the other entry validations, naming each employee and date; nothing is saved.
            $byEmployee = [];
            foreach ($entries as $entry) {
                $byEmployee[$entry['employee_id']][] = $entry['work_date'];
            }
            $outside = app(EmploymentEligibility::class)->outside($companyId, $byEmployee);
            if ($outside !== []) {
                $codes = Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->pluck('employee_code', 'id')->all();
                throw ValidationException::withMessages(['entries' => EmploymentEligibility::message('These roster entries are outside employment:', $outside, $codes)]);
            }
            foreach ($dates as $date) {
                $this->guard->assertNotFinalized($companyId, Carbon::createFromFormat('!Y-m-d', $date), Carbon::createFromFormat('!Y-m-d', $date), 'entries');
            }
            $shiftIds = array_values(array_filter(array_unique(array_map(fn (array $entry): ?string => $entry['shift_id'] ?? null, $entries))));
            if (Shift::query()->where('company_id', $companyId)->whereIn('id', $shiftIds)->count() !== count($shiftIds)) {
                throw ValidationException::withMessages(['entries' => 'Every shift must belong to the active company.']);
            }

            $saved = [];
            $skipped = [];
            foreach ($entries as $entry) {
                $shiftId = $entry['kind'] === 'off' ? null : ($entry['shift_id'] ?? null);
                $existing = ShiftAssignmentCandidate::query()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $entry['employee_id'])
                    ->where('candidate_kind', 'roster')
                    ->whereDate('roster_work_date', $entry['work_date'])
                    ->lockForUpdate()
                    ->first();
                if ($existing instanceof ShiftAssignmentCandidate && $existing->roster_state !== 'draft') {
                    $skipped[] = [
                        'employee_id' => $entry['employee_id'],
                        'work_date' => $entry['work_date'],
                        'reason' => $existing->roster_state === 'published'
                            ? 'A published entry already exists for this date. Published entries are not revised here.'
                            : 'An imported roster entry already exists for this date and is kept unchanged.',
                    ];

                    continue;
                }
                $previous = $existing instanceof ShiftAssignmentCandidate ? $this->entryRow($existing) : null;
                if ($existing instanceof ShiftAssignmentCandidate) {
                    $existing->shift_id = $shiftId;
                    $existing->roster_entry_kind = $entry['kind'];
                    if (! $existing->isDirty()) {
                        $saved[] = $this->entryRow($existing);

                        continue;
                    }
                    $existing->save();
                    $row = $existing;
                } else {
                    $row = ShiftAssignmentCandidate::query()->create([
                        'company_id' => $companyId,
                        'employee_id' => $entry['employee_id'],
                        'shift_id' => $shiftId,
                        'candidate_kind' => 'roster',
                        'roster_work_date' => $entry['work_date'],
                        'roster_entry_kind' => $entry['kind'],
                        'roster_state' => 'draft',
                    ]);
                }
                $this->audit($companyId, AuditEvent::SUBJECT_ROSTER_ENTRY, $row->id, AuditEvent::ACTION_ROSTER_ENTRY_SAVED, $previous, $this->entryRow($row));
                $saved[] = $this->entryRow($row);
            }

            return ['saved' => $saved, 'skipped' => $skipped];
        });
    }

    public function discard(string $companyId, string $entryId): void
    {
        DB::transaction(function () use ($companyId, $entryId): void {
            $entry = $this->entry($companyId, $entryId);
            if ($entry->roster_state !== 'draft') {
                throw ValidationException::withMessages(['entry_id' => 'Only a draft roster entry can be discarded.']);
            }
            $this->guard->assertMonthsOpen($companyId, [$entry->roster_work_date->toDateString()], 'entry_id');
            $previous = $this->entryRow($entry);
            $entry->delete();
            $this->audit($companyId, AuditEvent::SUBJECT_ROSTER_ENTRY, $entryId, AuditEvent::ACTION_ROSTER_ENTRY_DISCARDED, $previous, null);
        });
    }

    /**
     * @param  list<string>  $entryIds
     * @return array{published: list<array<string, mixed>>, skipped: list<array{entry_id: string, reason: string}>, impact: list<array<string, mixed>>}
     */
    public function publish(string $companyId, array $entryIds, bool $confirmImpact): array
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($companyId, $entryIds, $confirmImpact, $actorId): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            // ATT-FIX-03 (H8-F2): share-lock the employees first (the same order as saveDrafts, which
            // locks employees before entries), so an employment episode change is either seen here
            // or waits until publication commits.
            $employeeIds = ShiftAssignmentCandidate::query()->where('company_id', $companyId)->where('candidate_kind', 'roster')->whereIn('id', $entryIds)->distinct()->orderBy('employee_id')->pluck('employee_id')->all();
            Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->orderBy('id')->sharedLock()->get(['id']);
            $entries = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('candidate_kind', 'roster')
                ->whereIn('id', $entryIds)
                ->orderBy('employee_id')
                ->orderBy('roster_work_date')
                ->lockForUpdate()
                ->get();
            if ($entries->count() !== count(array_unique($entryIds))) {
                throw ValidationException::withMessages(['entry_ids' => 'Every roster entry must belong to the active company.']);
            }
            $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
            $zone = new \DateTimeZone($policy?->timezone ?? config('app.timezone'));
            $lockedMonths = RosterMonth::query()->where('company_id', $companyId)->where('lock_state', 'locked')->pluck('roster_month')->map(fn ($month): string => Carbon::parse($month)->format('Y-m'))->flip();

            $ready = collect();
            $skipped = [];
            foreach ($entries as $entry) {
                $reason = $this->publishBlocker($companyId, $entry, $entries, $lockedMonths, $zone);
                if ($reason !== null) {
                    $skipped[] = ['entry_id' => $entry->id, 'reason' => $reason];

                    continue;
                }
                $ready->push($entry);
            }

            $impact = [];
            if ($policy !== null && in_array($policy->shift_winner, ['roster', 'hybrid'], true)) {
                foreach ($ready as $entry) {
                    $date = $entry->roster_work_date->copy();
                    array_push($impact, ...$this->guard->impact($companyId, [$entry->employee_id], $date, $date));
                }
            }
            $this->guard->assertConfirmed($impact, $confirmImpact);

            $published = [];
            foreach ($ready as $entry) {
                $entry->roster_state = 'published';
                $entry->published_by_user_id = $actorId;
                $entry->published_at = now()->utc();
                $entry->save();
                $this->audit($companyId, AuditEvent::SUBJECT_ROSTER_ENTRY, $entry->id, AuditEvent::ACTION_ROSTER_ENTRY_PUBLISHED, ['roster_state' => 'draft'], ['roster_state' => 'published', 'published_by_user_id' => $actorId]);
                $published[] = $this->entryRow($entry);
            }

            return ['published' => $published, 'skipped' => $skipped, 'impact' => $impact];
        });
    }

    public function lockMonth(string $companyId, string $month): RosterMonth
    {
        $actorId = $this->actorId();
        $first = $this->month($month);

        return DB::transaction(function () use ($companyId, $first, $actorId): RosterMonth {
            AttendanceLocks::rosterMonthsExclusive($companyId);
            $row = RosterMonth::query()->where('company_id', $companyId)->whereDate('roster_month', $first->toDateString())->lockForUpdate()->first();
            if ($row instanceof RosterMonth && $row->lock_state === 'locked') {
                throw ValidationException::withMessages(['month' => 'This roster month is already locked.']);
            }
            $drafts = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('candidate_kind', 'roster')
                ->where('roster_state', 'draft')
                ->whereBetween('roster_work_date', [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()])
                ->count();
            if ($drafts > 0) {
                throw ValidationException::withMessages(['month' => $drafts.' draft roster entr'.($drafts === 1 ? 'y is' : 'ies are').' still open in this month. Publish or discard them before locking.']);
            }
            $row ??= new RosterMonth(['company_id' => $companyId, 'roster_month' => $first->toDateString()]);
            $row->lock_state = 'locked';
            $row->locked_by_user_id = $actorId;
            $row->locked_at = now()->utc();
            $row->save();
            $this->audit($companyId, AuditEvent::SUBJECT_ROSTER_MONTH, $row->id, AuditEvent::ACTION_ROSTER_MONTH_LOCKED, ['lock_state' => 'open'], ['lock_state' => 'locked', 'roster_month' => $first->format('Y-m')]);

            return $row;
        });
    }

    public function reopenMonth(string $companyId, string $month, string $reason): RosterMonth
    {
        $actorId = $this->actorId();
        $first = $this->month($month);

        return DB::transaction(function () use ($companyId, $first, $reason, $actorId): RosterMonth {
            AttendanceLocks::rosterMonthsExclusive($companyId);
            $row = RosterMonth::query()->where('company_id', $companyId)->whereDate('roster_month', $first->toDateString())->lockForUpdate()->first();
            if (! $row instanceof RosterMonth || $row->lock_state !== 'locked') {
                throw ValidationException::withMessages(['month' => 'Only a locked roster month can be reopened.']);
            }
            $this->guard->assertNotFinalized($companyId, $first, $first->copy()->endOfMonth(), 'month');
            $row->lock_state = 'open';
            $row->reopened_by_user_id = $actorId;
            $row->reopened_at = now()->utc();
            $row->reopen_reason = trim($reason);
            $row->save();
            $this->audit($companyId, AuditEvent::SUBJECT_ROSTER_MONTH, $row->id, AuditEvent::ACTION_ROSTER_MONTH_REOPENED, ['lock_state' => 'locked'], ['lock_state' => 'open', 'reason' => $row->reopen_reason, 'roster_month' => $first->format('Y-m')]);

            return $row;
        });
    }

    /**
     * Employee-wise monthly roster: one row per employee, one cell per day.
     *
     * @return array<string, mixed>
     */
    public function monthly(string $companyId, string $month, ?string $departmentId, int $page): array
    {
        $first = $this->month($month);
        $last = $first->copy()->endOfMonth();
        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->with('department')
            ->orderBy('employee_code')
            ->orderBy('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
        $ids = collect($employees->items())->pluck('id')->all();
        $entries = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'roster')
            ->whereIn('employee_id', $ids)
            ->whereBetween('roster_work_date', [$first->toDateString(), $last->toDateString()])
            ->with('shift')
            ->get()
            ->groupBy('employee_id');
        $assignments = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'default')
            ->whereIn('employee_id', $ids)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere(fn ($dated) => $dated
                ->whereDate('effective_from', '<=', $last->toDateString())
                ->where(fn ($open) => $open->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first->toDateString()))))
            ->with('shift')
            ->get()
            ->groupBy('employee_id');
        // ATT-FIX-03-F1 (D-H8-02): flag, read-only, entries on dates outside employment (for example a
        // published entry after a later separation). Nothing is changed; attendance ignores those days.
        $ranges = app(EmploymentEligibility::class)->ranges($companyId, $ids);
        $outside = fn (ShiftAssignmentCandidate $entry): bool => ! isset($ranges[$entry->employee_id]) || ! EmploymentEligibility::covers($ranges[$entry->employee_id], $entry->roster_work_date->toDateString());
        $lock = RosterMonth::query()->where('company_id', $companyId)->whereDate('roster_month', $first->toDateString())->first();
        $all = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'roster')
            ->whereBetween('roster_work_date', [$first->toDateString(), $last->toDateString()])
            ->when($departmentId !== null, fn ($query) => $query->whereIn('employee_id', Employee::query()->where('company_id', $companyId)->where('department_id', $departmentId)->select('id')))
            ->selectRaw("count(*) filter (where roster_state = 'draft') as drafts, count(*) filter (where roster_state = 'published') as published, count(*) filter (where roster_state is null) as imported")
            ->first();

        return [
            'month' => $first->format('Y-m'),
            'days' => collect(range(1, (int) $last->format('j')))->map(fn (int $day): string => $first->copy()->day($day)->toDateString())->all(),
            'lock_state' => $lock?->lock_state ?? 'open',
            'totals' => ['drafts' => (int) $all->drafts, 'published' => (int) $all->published, 'imported' => (int) $all->imported],
            'employees' => [
                'data' => collect($employees->items())->map(fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'display_name' => $employee->display_name,
                    'department_id' => $employee->department_id,
                    'department_name' => $employee->department?->name,
                    'entries' => ($entries[$employee->id] ?? collect())->mapWithKeys(fn (ShiftAssignmentCandidate $entry): array => [
                        $entry->roster_work_date->toDateString() => $this->entryRow($entry) + ['shift_name' => $entry->shift?->name, 'outside_employment' => $outside($entry)],
                    ])->all(),
                    'assignments' => ($assignments[$employee->id] ?? collect())->map(fn (ShiftAssignmentCandidate $row): array => [
                        'id' => $row->id,
                        'shift_id' => $row->shift_id,
                        'shift_name' => $row->shift?->name,
                        'effective_from' => $row->effective_from?->toDateString(),
                        'effective_to' => $row->effective_to?->toDateString(),
                    ])->values()->all(),
                ])->values()->all(),
                'current_page' => $employees->currentPage(),
                'last_page' => $employees->lastPage(),
                'per_page' => $employees->perPage(),
                'total' => $employees->total(),
            ],
        ];
    }

    /**
     * The signed-in member's own published roster for a month. Drafts and
     * imported rows are never shown. Future dates follow the company setting.
     *
     * @return array<string, mixed>
     */
    public function myRoster(string $companyId, string $userId, string $month): array
    {
        $first = $this->month($month);
        $employeeId = CompanyMembership::query()->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'active')->value('employee_id');
        if (! is_string($employeeId)) {
            throw ValidationException::withMessages(['employee_id' => 'Your account is not linked to an employee of this company.']);
        }
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
        $today = Carbon::now($policy?->timezone ?? config('app.timezone'))->startOfDay();
        $futureVisible = (bool) $policy?->employee_future_roster_visible;
        if (! $futureVisible && $first->greaterThan($today)) {
            throw ValidationException::withMessages(['month' => 'Future rosters are not visible for this company.']);
        }
        $last = $first->copy()->endOfMonth();
        $visibleTo = $futureVisible ? $last : ($last->lessThan($today) ? $last : $today);
        $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->first();
        $entries = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'roster')
            ->where('roster_state', 'published')
            ->whereBetween('roster_work_date', [$first->toDateString(), $visibleTo->toDateString()])
            ->with('shift')
            ->orderBy('roster_work_date')
            ->get();

        return [
            'month' => $first->format('Y-m'),
            'employee_code' => $employee?->employee_code,
            'display_name' => $employee?->display_name,
            'future_visible' => $futureVisible,
            'entries' => $entries->map(function (ShiftAssignmentCandidate $entry): array {
                $version = null;
                if ($entry->shift_id !== null) {
                    try {
                        $version = $this->resolver->version($entry->company_id, $entry->shift_id, $entry->roster_work_date);
                    } catch (ValidationException) {
                        $version = null;
                    }
                }

                return [
                    'work_date' => $entry->roster_work_date->toDateString(),
                    'weekday' => $entry->roster_work_date->format('l'),
                    'kind' => $entry->roster_entry_kind ?? 'shift',
                    'shift_name' => $entry->shift?->name,
                    'start_time' => $version === null ? null : substr((string) $version->start_time, 0, 5),
                    'end_time' => $version === null ? null : substr((string) $version->end_time, 0, 5),
                    'crosses_midnight' => $version?->crosses_midnight,
                    'roster_state' => $entry->roster_state,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, ShiftAssignmentCandidate>  $batch
     * @param  Collection<string, int>  $lockedMonths
     */
    private function publishBlocker(string $companyId, ShiftAssignmentCandidate $entry, Collection $batch, Collection $lockedMonths, \DateTimeZone $zone): ?string
    {
        $date = $entry->roster_work_date->copy();
        if ($entry->roster_state !== 'draft') {
            return $entry->roster_state === 'published' ? 'This entry is already published.' : 'Imported roster entries are not republished.';
        }
        if ($lockedMonths->has($date->format('Y-m'))) {
            return 'The roster month '.$date->format('Y-m').' is locked.';
        }
        // ATT-FIX-03 (H8-F2): employment may have changed since the draft was saved. The entry is not
        // published and stays a draft for correction or discard; it is never removed here.
        $outside = app(EmploymentEligibility::class)->outside($companyId, [$entry->employee_id => [$date->toDateString()]]);
        if ($outside !== []) {
            $who = (string) Employee::query()->where('company_id', $companyId)->whereKey($entry->employee_id)->value('employee_code').' '.$date->toDateString();

            return $outside[0]['reason'] === 'no_employment_record'
                ? $who.': the employee has no recorded employment period, so this entry is not published and stays a draft.'
                : $who.': the date is outside employment (joining to last working date), so this entry is not published and stays a draft.';
        }
        try {
            $this->guard->assertNotFinalized($companyId, $date, $date);
        } catch (ValidationException) {
            return 'This date falls inside a finalized attendance period.';
        }
        if ($entry->roster_entry_kind === 'off') {
            return null;
        }
        try {
            $version = $this->resolver->version($companyId, (string) $entry->shift_id, $date);
        } catch (ValidationException) {
            return 'The shift has no version in force on '.$date->toDateString().'.';
        }
        $window = ShiftWindow::bounds($date, $version, $zone);
        foreach ([$date->copy()->subDay(), $date->copy()->addDay()] as $neighbourDate) {
            $neighbour = $batch->first(fn (ShiftAssignmentCandidate $other): bool => $other->employee_id === $entry->employee_id && $other->roster_work_date->isSameDay($neighbourDate))
                ?? $this->resolver->rosterEntry($companyId, $entry->employee_id, $neighbourDate);
            if (! $neighbour instanceof ShiftAssignmentCandidate || $neighbour->shift_id === null) {
                continue;
            }
            try {
                $other = ShiftWindow::bounds($neighbourDate, $this->resolver->version($companyId, $neighbour->shift_id, $neighbourDate), $zone);
            } catch (ValidationException) {
                continue;
            }
            $shiftsOverlap = $window['shift_start']->lessThan($other['shift_end']) && $other['shift_start']->lessThan($window['shift_end']);
            if ($shiftsOverlap) {
                return 'The shift overlaps the scheduled shift on '.$neighbourDate->toDateString().'.';
            }
        }

        return null;
    }

    private function entry(string $companyId, string $entryId): ShiftAssignmentCandidate
    {
        $entry = ShiftAssignmentCandidate::query()->where('company_id', $companyId)->where('candidate_kind', 'roster')->where('id', $entryId)->lockForUpdate()->first();
        if (! $entry instanceof ShiftAssignmentCandidate) {
            throw ValidationException::withMessages(['entry_id' => 'This roster entry does not belong to the active company.']);
        }

        return $entry;
    }

    private function month(string $month): Carbon
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw ValidationException::withMessages(['month' => 'The month must be written as YYYY-MM.']);
        }

        return Carbon::createFromFormat('!Y-m-d', $month.'-01');
    }

    /**
     * @return array<string, mixed>
     */
    private function entryRow(ShiftAssignmentCandidate $entry): array
    {
        return [
            'id' => $entry->id,
            'employee_id' => $entry->employee_id,
            'work_date' => $entry->roster_work_date?->toDateString(),
            'kind' => $entry->roster_entry_kind ?? 'shift',
            'shift_id' => $entry->shift_id,
            'roster_state' => $entry->roster_state ?? 'imported',
            'published_at' => $entry->published_at?->toIso8601String(),
        ];
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'A roster change requires the acting user.']);
        }

        return $actorId;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $companyId, string $subjectKind, string $subjectId, string $action, ?array $previous, ?array $new): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, $subjectKind, $subjectId, $action, $previous, $new);
    }
}
