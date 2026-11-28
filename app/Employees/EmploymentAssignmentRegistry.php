<?php

namespace App\Employees;

use App\Attendance\AttendanceLocks;
use App\Attendance\ScheduleChangeGuard;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\LocationNode;
use App\Models\RosterMonth;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Records effective-dated employment facts (department, designation, branch,
 * location) as half-open intervals [effective_from, effective_to).
 *
 * Phase 1 rules: changes take effect on a date no later than the company's
 * today, inside the employee's Open episode, after the start of the current
 * fact of that kind, and never on dates covered by a finalized attendance
 * period or a locked roster month (the whole affected range runs from the
 * effective date onwards). A change closes the open interval once and inserts
 * the next one; closed intervals are never touched. Only a location may be
 * ended without a replacement. Corrections, future dates and closed-episode
 * history are later workflows.
 *
 * Lock order (no cycles with existing writers): referenced masters FOR SHARE in
 * the order branch -> location node -> department -> designation, then the
 * employee row FOR UPDATE, the Open episode FOR SHARE, the roster-month
 * advisory lock (shared), then the attendance period advisory lock (shared).
 * Withdrawal guards lock the master row first and only read assignments.
 */
class EmploymentAssignmentRegistry
{
    /** Request field => fact kind. */
    public const FIELDS = [
        'department_id' => 'department',
        'designation_id' => 'designation',
        'branch_id' => 'branch',
        'location_node_id' => 'location',
    ];

    private static ?bool $tableExists = null;

    public function __construct(private ScheduleChangeGuard $guard) {}

    /**
     * @return Collection<int, EmploymentAssignment>
     */
    public function history(string $companyId, string $employeeId): Collection
    {
        return EmploymentAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->orderBy('fact_kind')
            ->orderBy('effective_from')
            ->get();
    }

    /**
     * True when a current or future fact of this company references the record.
     * Without the table no fact can exist, so the answer is false.
     */
    public function hasCurrentReference(string $companyId, string $column, string $recordId): bool
    {
        if (! in_array($column, array_keys(self::FIELDS), true)) {
            throw new \InvalidArgumentException('Unknown assignment reference column.');
        }
        self::$tableExists ??= Schema::hasTable('employment_assignments');
        if (! self::$tableExists) {
            return false;
        }
        [$today] = $this->today($companyId);

        return EmploymentAssignment::query()
            ->where('company_id', $companyId)
            ->where($column, $recordId)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>', $today))
            ->exists();
    }

    /**
     * @param  array<string, ?string>  $changes  request field => new reference (null only for location_node_id)
     * @return array{started: list<EmploymentAssignment>, ended: list<EmploymentAssignment>, department_id: ?string}
     */
    public function record(string $companyId, string $employeeId, string $effectiveFrom, string $reason, array $changes, string $source = 'manual'): array
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Employment assignment changes require the acting user.']);
        }
        // Internal callers only; the HTTP request never supplies a source.
        // 'migration' is used only by the approved initial-fact importer; it still writes an open interval with every check below.
        if (! in_array($source, ['manual', 'legacy_department', 'migration'], true)) {
            throw new \InvalidArgumentException('Unsupported employment assignment source.');
        }
        $changes = array_intersect_key($changes, self::FIELDS);
        if ($changes === []) {
            throw ValidationException::withMessages(['changes' => 'Provide at least one of department, designation, branch or location.']);
        }
        foreach ($changes as $field => $value) {
            if ($value === null && $field !== 'location_node_id') {
                throw ValidationException::withMessages([$field => 'Only a location can be ended without a replacement.']);
            }
        }
        [$today, $todayBasis] = $this->today($companyId);
        $date = Carbon::createFromFormat('!Y-m-d', $effectiveFrom);
        if ($date->toDateString() > $today) {
            throw ValidationException::withMessages(['effective_from' => 'Future-dated assignments are not available yet. Use a date no later than '.$today.'.']);
        }
        $from = $date->toDateString();

        return DB::transaction(function () use ($companyId, $employeeId, $from, $reason, $changes, $actorId, $today, $todayBasis, $source): array {
            // 1. Referenced masters, FOR SHARE, fixed order: branch -> location node -> department -> designation.
            $node = null;
            $newBranch = null;
            $nodeId = $changes['location_node_id'] ?? null;
            $nodeBranchId = $nodeId !== null
                ? LocationNode::query()->where('company_id', $companyId)->where('id', $nodeId)->value('branch_id')
                : null;
            if ($nodeId !== null && $nodeBranchId === null) {
                throw ValidationException::withMessages(['location_node_id' => 'Choose an active location of the active company.']);
            }
            $branchIds = array_values(array_unique(array_filter([$changes['branch_id'] ?? null, $nodeBranchId])));
            sort($branchIds);
            $branches = [];
            foreach ($branchIds as $branchId) {
                $branches[$branchId] = Branch::query()->where('company_id', $companyId)->where('id', $branchId)->sharedLock()->first();
            }
            if (array_key_exists('branch_id', $changes)) {
                $newBranch = $branches[$changes['branch_id']] ?? null;
                $this->assertActive($newBranch, 'branch_id', 'Choose an active branch of the active company.');
            }
            if ($nodeId !== null) {
                $this->assertActive($branches[$nodeBranchId] ?? null, 'location_node_id', 'This location\'s branch is withdrawn.');
                $node = LocationNode::query()->where('company_id', $companyId)->where('id', $nodeId)->sharedLock()->first();
                $this->assertActive($node, 'location_node_id', 'Choose an active location of the active company.');
            }
            if (array_key_exists('department_id', $changes)) {
                $this->assertActive(
                    Department::query()->where('company_id', $companyId)->where('id', $changes['department_id'])->sharedLock()->first(),
                    'department_id',
                    'Choose an active department of the active company.',
                );
            }
            if (array_key_exists('designation_id', $changes)) {
                $this->assertActive(
                    Designation::query()->where('company_id', $companyId)->where('id', $changes['designation_id'])->sharedLock()->first(),
                    'designation_id',
                    'Choose an active designation of the active company.',
                );
            }

            // 2. Employee row, then the Open episode.
            $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->lockForUpdate()->first();
            if (! $employee instanceof Employee) {
                throw ValidationException::withMessages(['employee_id' => 'This employee does not belong to the active company.']);
            }
            $episode = EmploymentEpisode::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->where('episode_status', 'Open')
                ->sharedLock()
                ->first();
            if (! $episode instanceof EmploymentEpisode) {
                throw ValidationException::withMessages(['employment_episode_id' => 'Create an employment episode with a verified joining date first. Assignments are recorded only for an Open employment.']);
            }
            $joining = Carbon::parse($episode->joining_date)->toDateString();
            if ($from < $joining) {
                throw ValidationException::withMessages(['effective_from' => 'The date is before this employment\'s joining date ('.$joining.').']);
            }

            // 3. Locked roster months, then finalized attendance periods, for every date from the effective date onwards.
            AttendanceLocks::rosterMonthsShared($companyId);
            $this->assertNoLockedRosterMonthFrom($companyId, $from);
            $this->guard->assertNotFinalized($companyId, Carbon::createFromFormat('!Y-m-d', $from), null, 'effective_from');

            // 4. Current history, per kind.
            $rows = EmploymentAssignment::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->get();
            $staleOpen = $rows->first(fn (EmploymentAssignment $row): bool => $row->effective_to === null && $row->employment_episode_id !== $episode->id);
            if ($staleOpen instanceof EmploymentAssignment) {
                throw ValidationException::withMessages(['employment_episode_id' => 'Assignments from a previous employment are still open. Close the previous employment\'s assignments first.']);
            }
            $open = [];
            $lastEnd = [];
            foreach ($rows as $row) {
                if ($row->effective_to === null) {
                    $open[$row->fact_kind] = $row;
                } else {
                    $end = $row->effective_to->toDateString();
                    $lastEnd[$row->fact_kind] = max($lastEnd[$row->fact_kind] ?? $end, $end);
                }
            }

            foreach ($changes as $field => $value) {
                $kind = self::FIELDS[$field];
                $current = $open[$kind] ?? null;
                if ($current instanceof EmploymentAssignment) {
                    if ($current->referenceId() === $value) {
                        throw ValidationException::withMessages([$field => 'No change: this is already the current '.$kind.'.']);
                    }
                    $start = $current->effective_from->toDateString();
                    if ($from <= $start) {
                        throw ValidationException::withMessages(['effective_from' => 'The current '.$kind.' started on '.$start.'. A change must take effect after that date; corrections are not available yet.']);
                    }
                } elseif ($value === null) {
                    throw ValidationException::withMessages([$field => 'There is no current location to end.']);
                } elseif (isset($lastEnd[$kind]) && $from < $lastEnd[$kind]) {
                    throw ValidationException::withMessages(['effective_from' => 'The '.$kind.' history already runs to '.$lastEnd[$kind].'. A new '.$kind.' cannot start earlier.']);
                }
            }

            // 5. Branch / location coverage at and after the effective date.
            $branchAtDate = array_key_exists('branch_id', $changes) ? $changes['branch_id'] : (isset($open['branch']) ? $open['branch']->branch_id : null);
            if ($nodeId !== null) {
                if ($branchAtDate === null) {
                    throw ValidationException::withMessages(['location_node_id' => 'Record the branch before the location.']);
                }
                if (! array_key_exists('branch_id', $changes) && $open['branch']->effective_from->toDateString() > $from) {
                    throw ValidationException::withMessages(['location_node_id' => 'The current branch starts after this date, so the location would not be covered by a branch.']);
                }
                if ($nodeBranchId !== $branchAtDate) {
                    throw ValidationException::withMessages(['location_node_id' => 'Choose a location that belongs to the branch.']);
                }
            }
            if (array_key_exists('branch_id', $changes) && ! array_key_exists('location_node_id', $changes)
                && isset($open['location']) && $open['location']->branch_id !== $changes['branch_id']) {
                throw ValidationException::withMessages(['location_node_id' => 'Choose a location in the new branch or end the current location.']);
            }

            // 6. Close, then insert; audit each interval.
            $started = [];
            $ended = [];
            $now = now();
            $trail = app(EmployeeAuditTrail::class);
            foreach ($changes as $field => $value) {
                $kind = self::FIELDS[$field];
                $current = $open[$kind] ?? null;
                if ($current instanceof EmploymentAssignment) {
                    EmploymentAssignment::query()
                        ->where('company_id', $companyId)
                        ->where('id', $current->id)
                        ->whereNull('effective_to')
                        ->update(['effective_to' => $from, 'closed_at' => $now, 'closed_by_user_id' => $actorId]);
                    $closed = $current->fresh();
                    $ended[] = $closed;
                    $trail->record($companyId, AuditEvent::SUBJECT_EMPLOYEE, $employeeId, AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_ENDED,
                        ['assignment_id' => $current->id, 'fact_kind' => $kind, $field => $current->referenceId(), 'effective_from' => $current->effective_from->toDateString(), 'effective_to' => null],
                        ['assignment_id' => $current->id, 'fact_kind' => $kind, $field => $current->referenceId(), 'effective_to' => $from, 'today_basis' => $todayBasis],
                        $reason,
                    );
                }
                if ($value === null) {
                    continue;
                }
                // Source and actor are set here, never taken from the request. New rows are always open.
                $attributes = [
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'employment_episode_id' => $episode->id,
                    'fact_kind' => $kind,
                    $field => $value,
                    'effective_from' => $from,
                    'source' => $source,
                    'reason' => $reason,
                    'created_by_user_id' => $actorId,
                ];
                if ($kind === 'location') {
                    // A location row carries its node's branch; the composite foreign key proves the pair.
                    $attributes['branch_id'] = $nodeBranchId;
                }
                $row = EmploymentAssignment::query()->create($attributes);
                $started[] = $row;
                $trail->record($companyId, AuditEvent::SUBJECT_EMPLOYEE, $employeeId, AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_STARTED,
                    null,
                    ['assignment_id' => $row->id, 'fact_kind' => $kind, $field => $value, 'effective_from' => $from, 'employment_episode_id' => $episode->id, 'today_basis' => $todayBasis],
                    $reason,
                );
            }

            // 7. Department mirror: the department fact covering today (always the new one, since dates are never later than today).
            if (array_key_exists('department_id', $changes) && $employee->department_id !== $changes['department_id']) {
                $previous = $employee->department_id;
                $employee->department_id = $changes['department_id'];
                $employee->save();
                $trail->record($companyId, AuditEvent::SUBJECT_EMPLOYEE, $employeeId, AuditEvent::ACTION_DEPARTMENT_ASSIGNED,
                    ['department_id' => $previous],
                    ['department_id' => $employee->department_id, 'source' => 'employment_assignment'],
                    $reason,
                );
            }

            return ['started' => $started, 'ended' => $ended, 'department_id' => $employee->department_id];
        });
    }

    /**
     * True when the employee has any recorded fact. Every lifecycle guard
     * below is skipped when this is false, so employees without facts keep
     * exactly the previous episode behaviour.
     */
    public function hasFacts(string $companyId, string $employeeId): bool
    {
        self::$tableExists ??= Schema::hasTable('employment_assignments');
        if (! self::$tableExists) {
            return false;
        }

        return EmploymentAssignment::query()->where('company_id', $companyId)->where('employee_id', $employeeId)->exists();
    }

    /**
     * The reference of the open fact of a kind, or null.
     */
    public function openReference(string $companyId, string $employeeId, string $kind): ?string
    {
        if (! $this->hasFacts($companyId, $employeeId)) {
            return null;
        }
        $row = EmploymentAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('fact_kind', $kind)
            ->whereNull('effective_to')
            ->first();

        return $row?->referenceId();
    }

    /**
     * Checks an episode create or update against recorded facts. The caller
     * holds the employee row FOR UPDATE and runs inside its transaction.
     *
     * Returns the open facts of this episode that must close at
     * last_working_date + 1 because the episode is being ended (empty otherwise).
     * Ending an employment with facts is refused when the closing range touches a
     * finalized attendance period or a locked roster month (same guards and
     * advisory locks as an assignment change).
     *
     * @return list<EmploymentAssignment>
     */
    public function assertEpisodeChangeAllowed(
        string $companyId,
        string $employeeId,
        ?EmploymentEpisode $existing,
        string $joining,
        ?string $lastWorking,
        string $status,
    ): array {
        if (! $this->hasFacts($companyId, $employeeId)) {
            return [];
        }
        $facts = EmploymentAssignment::query()->where('company_id', $companyId)->where('employee_id', $employeeId)->get();
        $ownId = $existing?->id;
        $own = $facts->filter(fn (EmploymentAssignment $row): bool => $row->employment_episode_id === $ownId);
        $others = $facts->reject(fn (EmploymentAssignment $row): bool => $row->employment_episode_id === $ownId);

        // 1. No overlap with another employment that has facts; no open facts left on one when this employment is Open.
        $otherIds = $others->pluck('employment_episode_id')->unique()->values()->all();
        if ($otherIds !== []) {
            if ($status === 'Open' && $others->contains(fn (EmploymentAssignment $row): bool => $row->effective_to === null)) {
                throw ValidationException::withMessages(['episode_status' => 'Assignments from a previous employment are still open. End that employment with its last working date first.']);
            }
            $episodes = EmploymentEpisode::query()->where('company_id', $companyId)->where('employee_id', $employeeId)->whereIn('id', $otherIds)->get();
            foreach ($episodes as $other) {
                $otherStart = Carbon::parse($other->joining_date)->toDateString();
                $otherEnd = $other->last_working_date === null ? null : Carbon::parse($other->last_working_date)->toDateString();
                $overlaps = ($otherEnd === null || $joining <= $otherEnd) && ($lastWorking === null || $otherStart <= $lastWorking);
                if ($overlaps) {
                    throw ValidationException::withMessages(['joining_date' => 'These dates overlap another employment ('.$otherStart.' to '.($otherEnd ?? 'open').') that has recorded assignments.']);
                }
            }
        }

        if ($own->isEmpty()) {
            return [];
        }

        // 2. This employment's own history must stay inside its dates.
        $firstStart = $own->min(fn (EmploymentAssignment $row): string => $row->effective_from->toDateString());
        if ($joining > $firstStart) {
            throw ValidationException::withMessages(['joining_date' => 'Assignments for this employment start on '.$firstStart.'. The joining date cannot be later than that.']);
        }
        $wasOpen = $existing?->episode_status === 'Open';
        if (! $wasOpen) {
            $oldLast = $existing?->last_working_date === null ? null : Carbon::parse($existing->last_working_date)->toDateString();
            if ($lastWorking !== $oldLast) {
                throw ValidationException::withMessages(['last_working_date' => 'Assignments for this employment already end on the recorded last working date. Corrections are not available yet.']);
            }

            return [];
        }
        if ($status === 'Open') {
            return [];
        }

        // 3. Ending this employment: a verified last working date closes every open fact at L + 1.
        if ($lastWorking === null) {
            throw ValidationException::withMessages(['last_working_date' => 'A last working date is required to end an employment with recorded assignments.']);
        }
        $end = Carbon::createFromFormat('!Y-m-d', $lastWorking)->addDay()->toDateString();
        foreach ($own as $row) {
            if ($row->effective_from->toDateString() >= $end
                || ($row->effective_to !== null && $row->effective_to->toDateString() > $end)) {
                throw ValidationException::withMessages(['last_working_date' => 'A recorded assignment runs after this last working date. Corrections are not available yet.']);
            }
        }
        $open = $own->filter(fn (EmploymentAssignment $row): bool => $row->effective_to === null)->values()->all();
        if ($open !== []) {
            // Closing changes attribution from L + 1 onwards: refuse it inside locked or finalized ranges.
            AttendanceLocks::rosterMonthsShared($companyId);
            $this->assertNoLockedRosterMonthFrom($companyId, $end, 'last_working_date');
            $this->guard->assertNotFinalized($companyId, Carbon::createFromFormat('!Y-m-d', $end), null, 'last_working_date');
        }

        return $open;
    }

    /**
     * Closes the given open facts at $end (exclusive) after their episode ended.
     * The caller holds the employee row and has run assertEpisodeChangeAllowed().
     *
     * @param  list<EmploymentAssignment>  $rows
     */
    public function closeForEpisodeEnd(string $companyId, string $employeeId, string $episodeId, string $end, array $rows, string $reason): void
    {
        if ($rows === []) {
            return;
        }
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Employment assignment changes require the acting user.']);
        }
        $now = now();
        $trail = app(EmployeeAuditTrail::class);
        foreach ($rows as $row) {
            $closed = EmploymentAssignment::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->where('employment_episode_id', $episodeId)
                ->where('id', $row->id)
                ->whereNull('effective_to')
                ->update(['effective_to' => $end, 'closed_at' => $now, 'closed_by_user_id' => $actorId]);
            if ($closed !== 1) {
                throw ValidationException::withMessages(['last_working_date' => 'An assignment changed while ending this employment. Try again.']);
            }
            $column = EmploymentAssignment::KIND_COLUMNS[$row->fact_kind];
            $trail->record($companyId, AuditEvent::SUBJECT_EMPLOYEE, $employeeId, AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_ENDED,
                ['assignment_id' => $row->id, 'fact_kind' => $row->fact_kind, $column => $row->referenceId(), 'effective_from' => $row->effective_from->toDateString(), 'effective_to' => null],
                ['assignment_id' => $row->id, 'fact_kind' => $row->fact_kind, $column => $row->referenceId(), 'effective_to' => $end, 'ended_by_episode' => $episodeId],
                $reason,
            );
        }
    }

    /**
     * The company's current date: its attendance policy time zone, or the
     * application time zone when the company has no policy.
     *
     * @return array{0: string, 1: string}
     */
    public function today(string $companyId): array
    {
        $zone = AttendancePolicy::query()->where('company_id', $companyId)->value('timezone');
        if (is_string($zone) && trim($zone) !== '') {
            return [Carbon::now(trim($zone))->toDateString(), 'company_policy:'.trim($zone)];
        }
        $app = (string) config('app.timezone');

        return [Carbon::now($app)->toDateString(), 'app_timezone:'.$app];
    }

    private function assertActive(?Model $record, string $field, string $message): void
    {
        if ($record === null || $record->getAttribute('status') !== 'Active') {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function assertNoLockedRosterMonthFrom(string $companyId, string $from, string $field = 'effective_from'): void
    {
        $locked = RosterMonth::query()
            ->where('company_id', $companyId)
            ->where('lock_state', 'locked')
            ->whereDate('roster_month', '>=', Carbon::createFromFormat('!Y-m-d', $from)->startOfMonth()->toDateString())
            ->orderBy('roster_month')
            ->pluck('roster_month')
            ->map(fn ($month): string => Carbon::parse($month)->format('Y-m'));
        if ($locked->isNotEmpty()) {
            throw ValidationException::withMessages([$field => 'The roster for '.$locked->implode(', ').' is locked. Reopen the month with a reason before changing assignments from this date.']);
        }
    }
}
