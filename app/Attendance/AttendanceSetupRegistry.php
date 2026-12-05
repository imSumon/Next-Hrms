<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceLeaveStatusCode;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Company attendance setup: the policy, shifts, effective-dated shift versions,
 * and each employee's default shift. A shift version is never edited except
 * to close an open-ended version the day before its successor starts, and only
 * when no calculated result and no finalized period depends on the closed span.
 * Roster, margin and status-catalogue configuration are not handled here.
 */
class AttendanceSetupRegistry
{
    /**
     * Policy fields this setup may change. The shift winner, punch selection,
     * correction fields and roster codes keep their stored values.
     *
     * @var list<string>
     */
    public const POLICY_FIELDS = [
        'timezone',
        'grace_seconds',
        'late_measured_from',
        'early_threshold_seconds',
        'present_status_code',
        'incomplete_status_code',
        'holiday_status_code',
        'holiday_attended_status_code',
    ];

    /** ATT-FIX-01A (B1): weekly-off status codes, saved only when the caller sends them. */
    public const NON_WORKING_FIELDS = ['non_working_status_code', 'non_working_attended_status_code'];

    /** ATT-FIX-02 (B2): correction and missing-punch request settings, saved only when the caller sends them. */
    public const REQUEST_SETTING_FIELDS = ['correction_fields', 'missing_punch_requests'];

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $companyId): array
    {
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
        $shifts = Shift::query()
            ->where('company_id', $companyId)
            ->with(['versions' => fn ($query) => $query->orderBy('effective_from')->orderBy('id')])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
        $usedVersionIds = AttendanceDayResultVersion::query()
            ->where('company_id', $companyId)
            ->distinct()
            ->pluck('shift_version_id')
            ->flip();
        $assignments = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'default')
            ->whereNull('effective_from')
            ->with(['employee', 'shift'])
            ->get()
            ->sortBy(fn (ShiftAssignmentCandidate $candidate): string => (string) $candidate->employee?->employee_code)
            ->values();

        return [
            // timezone_locked and the four read-only fields (ATT-WINDOW-02B-3C-2) are added here
            // only, so the policy audit payload (policyRow) is unchanged. Setup never writes them.
            'policy' => $policy === null ? null : $this->policyRow($policy) + [
                'timezone_locked' => $this->timezoneLocked($companyId),
                'non_working_status_code' => $policy->non_working_status_code,
                'non_working_attended_status_code' => $policy->non_working_attended_status_code,
                'correction_fields' => (string) $policy->correction_fields,
                'missing_punch_requests' => (bool) $policy->missing_punch_requests,
                // ATT-CALC-LOGIC-03: the stored rule; a database without the column behaves as the default.
                'single_punch_rule' => $policy->getAttribute('single_punch_rule') ?? AttendancePolicy::SINGLE_PUNCH_TREAT_AS_IN,
                // PUNCH-CONF-002: 0 = off; a database without the column behaves as off.
                'duplicate_punch_seconds' => (int) ($policy->getAttribute('duplicate_punch_seconds') ?? 0),
            ],
            'shifts' => $shifts->map(fn (Shift $shift): array => [
                'id' => $shift->id,
                'name' => $shift->name,
                'versions' => $shift->versions->map(fn (ShiftVersion $version): array => $this->versionRow($version) + [
                    'used_by_results' => $usedVersionIds->has($version->id),
                ])->values()->all(),
            ])->values()->all(),
            'default_assignments' => $assignments->map(fn (ShiftAssignmentCandidate $candidate): array => [
                'employee_id' => $candidate->employee_id,
                'employee_code' => $candidate->employee?->employee_code,
                'display_name' => $candidate->employee?->display_name,
                'shift_id' => $candidate->shift_id,
                'shift_name' => $candidate->shift?->name,
            ])->all(),
            'leave_status_codes' => $this->leaveStatusCodes($companyId),
            'combined_leave_status_code' => $policy?->getAttribute('combined_leave_status_code'),
            'punch_window_defaults' => app(PunchWindowDefaultRegistry::class)->list($companyId),
        ];
    }

    /**
     * The company-wide status for a day covered by two separately approved
     * half-day requests, whatever their leave types. Calculated days keep their
     * stored status until recalculated.
     */
    public function saveCombinedLeaveStatusCode(string $companyId, string $code): AttendancePolicy
    {
        $code = trim($code);
        if ($code === '') {
            throw ValidationException::withMessages(['combined_leave_status_code' => 'A combined leave status code is required.']);
        }

        return $this->guarded(function () use ($companyId, $code): AttendancePolicy {
            $this->lockCompany($companyId);
            $policy = AttendancePolicy::query()->where('company_id', $companyId)->lockForUpdate()->first();
            if (! $policy instanceof AttendancePolicy) {
                throw ValidationException::withMessages(['combined_leave_status_code' => 'Create the attendance policy before setting the combined leave status code.']);
            }
            $previous = $policy->getAttribute('combined_leave_status_code');
            if ($previous === $code) {
                return $policy;
            }
            $policy->forceFill(['combined_leave_status_code' => $code])->save();
            $this->audit($companyId, AuditEvent::SUBJECT_ATTENDANCE_POLICY, $policy->id, AuditEvent::ACTION_ATTENDANCE_COMBINED_LEAVE_STATUS_SAVED, ['combined_leave_status_code' => $previous], ['combined_leave_status_code' => $code]);

            return $policy;
        });
    }

    /**
     * Replaces every setup-managed policy field; an omitted field is cleared.
     * Exception (ATT-CALC-LOGIC-03, D5): an omitted single_punch_rule keeps its
     * stored value, and a new policy takes the database default (treat_as_in).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function savePolicy(string $companyId, array $attributes): AttendancePolicy
    {
        $values = [];
        foreach (self::POLICY_FIELDS as $field) {
            $values[$field] = $attributes[$field] ?? null;
        }
        if (array_key_exists('single_punch_rule', $attributes)) {
            $rule = $attributes['single_punch_rule'];
            if (! is_string($rule) || ! in_array($rule, AttendancePolicy::SINGLE_PUNCH_RULES, true)) {
                throw ValidationException::withMessages([
                    'single_punch_rule' => 'The single-punch rule must be treat_as_in or by_shift_position.',
                ]);
            }
            $values['single_punch_rule'] = $rule;
        }
        // PUNCH-CONF-002 (revised): near-duplicate suppression window; an omitted value keeps
        // the stored one, and a new policy takes the database default 0 (off).
        if (array_key_exists('duplicate_punch_seconds', $attributes)) {
            $seconds = $attributes['duplicate_punch_seconds'];
            if (! is_int($seconds) && ! (is_string($seconds) && ctype_digit($seconds))) {
                throw ValidationException::withMessages(['duplicate_punch_seconds' => 'The duplicate punch window is a whole number of seconds from 0 (off) to 600.']);
            }
            if ((int) $seconds < 0 || (int) $seconds > 600) {
                throw ValidationException::withMessages(['duplicate_punch_seconds' => 'The duplicate punch window is a whole number of seconds from 0 (off) to 600.']);
            }
            $values['duplicate_punch_seconds'] = (int) $seconds;
        }
        // ATT-FIX-01A (B1): the weekly-off codes are optional; an omitted field keeps the stored
        // value (so a caller that does not send them never clears a configured code).
        foreach (self::NON_WORKING_FIELDS as $field) {
            if (array_key_exists($field, $attributes)) {
                $code = $attributes[$field];
                if ($code !== null && (! is_string($code) || trim($code) === '' || mb_strlen(trim($code)) > 40)) {
                    throw ValidationException::withMessages([$field => 'A weekly-off status code is text of at most 40 characters.']);
                }
                $values[$field] = $code === null ? null : trim($code);
            }
        }
        // ATT-FIX-02 (B2): which fields HR may correct, and whether missing-punch requests are
        // accepted. Optional; an omitted setting keeps the stored value. These settings only allow
        // the requests: submitting and deciding them still need their own grants (punch-recording
        // writer, decide_attendance_correction, review_missing_punch).
        if (array_key_exists('correction_fields', $attributes)) {
            $fields = $attributes['correction_fields'] ?? '';
            if (! is_string($fields) || ! in_array($fields, AttendancePolicy::CORRECTION_FIELD_OPTIONS, true)) {
                throw ValidationException::withMessages(['correction_fields' => 'Correction fields must be empty (no correction) or status_code.']);
            }
            $values['correction_fields'] = $fields;
        }
        if (array_key_exists('missing_punch_requests', $attributes)) {
            $allowed = $attributes['missing_punch_requests'];
            if (! is_bool($allowed) && ! in_array($allowed, [0, 1, '0', '1'], true)) {
                throw ValidationException::withMessages(['missing_punch_requests' => 'Missing-punch requests must be enabled or disabled.']);
            }
            $values['missing_punch_requests'] = (bool) $allowed;
        }

        return $this->guarded(function () use ($companyId, $values): AttendancePolicy {
            // B5 (ATT-WINDOW-02B-1): the exclusive period lock first, as in finalize(), so
            // in-flight attendance writers finish before the timezone check below.
            AttendanceLocks::periodsExclusive($companyId);
            $this->lockCompany($companyId);
            $policy = AttendancePolicy::query()->where('company_id', $companyId)->lockForUpdate()->first();
            if ($policy instanceof AttendancePolicy
                && $values['timezone'] !== null
                && $values['timezone'] !== $policy->timezone
                && $this->timezoneLocked($companyId)) {
                throw ValidationException::withMessages([
                    'timezone' => 'The attendance timezone cannot change after attendance has been calculated for this company.',
                ]);
            }
            $this->assertNonWorkingCodes($policy, $values);
            if (! $policy instanceof AttendancePolicy) {
                $policy = AttendancePolicy::query()->create($values + [
                    'company_id' => $companyId,
                    'shift_winner' => 'default',
                    'punch_selection' => 'first_and_last',
                    'correction_fields' => '',
                ]);
                // A rule given at creation is audited with it; otherwise the payload is unchanged.
                $this->audit($companyId, AuditEvent::SUBJECT_ATTENDANCE_POLICY, $policy->id, AuditEvent::ACTION_ATTENDANCE_POLICY_CREATED, null, $this->policyRow($policy) + (isset($values['single_punch_rule']) ? ['single_punch_rule' => $values['single_punch_rule']] : []) + (isset($values['duplicate_punch_seconds']) ? ['duplicate_punch_seconds' => $values['duplicate_punch_seconds']] : []) + array_intersect_key($values, array_flip([...self::NON_WORKING_FIELDS, ...self::REQUEST_SETTING_FIELDS])));

                return $policy;
            }

            $previous = $policy->only(array_keys($values));
            $policy->fill($values);
            $changed = array_keys($policy->getDirty());
            if ($changed === []) {
                return $policy;
            }
            $policy->save();
            $this->audit(
                $companyId,
                AuditEvent::SUBJECT_ATTENDANCE_POLICY,
                $policy->id,
                AuditEvent::ACTION_ATTENDANCE_POLICY_UPDATED,
                array_intersect_key($previous, array_flip($changed)),
                $policy->only($changed),
            );

            return $policy;
        });
    }

    public function createShift(string $companyId, string $name): Shift
    {
        $name = trim($name);

        return $this->guarded(function () use ($companyId, $name): Shift {
            $this->lockCompany($companyId);
            $taken = Shift::query()
                ->where('company_id', $companyId)
                ->whereRaw('lower(btrim(name)) = lower(?)', [$name])
                ->exists();
            if ($taken) {
                throw ValidationException::withMessages([
                    'name' => 'A shift with this name already exists in this company.',
                ]);
            }
            $shift = Shift::query()->create(['company_id' => $companyId, 'name' => $name]);
            $this->audit($companyId, AuditEvent::SUBJECT_SHIFT, $shift->id, AuditEvent::ACTION_SHIFT_CREATED, null, ['name' => $shift->name]);

            return $shift;
        });
    }

    /**
     * Sets the company shift rule and the employee future-roster visibility.
     * A rule change can alter every open calculated day, so it reports them and
     * waits for confirmation; nothing is recalculated here.
     */
    public function saveScheduleRule(string $companyId, string $shiftWinner, bool $futureVisible, bool $confirmImpact): AttendancePolicy
    {
        return $this->guarded(function () use ($companyId, $shiftWinner, $futureVisible, $confirmImpact): AttendancePolicy {
            $this->lockCompany($companyId);
            $policy = AttendancePolicy::query()->where('company_id', $companyId)->lockForUpdate()->first();
            if (! $policy instanceof AttendancePolicy) {
                throw ValidationException::withMessages(['shift_winner' => 'Create the attendance policy before choosing the shift rule.']);
            }
            $previous = ['shift_winner' => $policy->shift_winner, 'employee_future_roster_visible' => (bool) $policy->employee_future_roster_visible];
            if ($policy->shift_winner !== $shiftWinner) {
                app(ScheduleChangeGuard::class)->assertConfirmed($this->openCalculatedDays($companyId), $confirmImpact);
            }
            $policy->shift_winner = $shiftWinner;
            $policy->employee_future_roster_visible = $futureVisible;
            if (! $policy->isDirty()) {
                return $policy;
            }
            $policy->save();
            $this->audit($companyId, AuditEvent::SUBJECT_ATTENDANCE_POLICY, $policy->id, AuditEvent::ACTION_SCHEDULE_RULE_UPDATED, $previous, ['shift_winner' => $shiftWinner, 'employee_future_roster_visible' => $futureVisible]);

            return $policy;
        });
    }

    /**
     * @param  array{start_time: string, end_time: string, crosses_midnight: bool, effective_from: string, effective_to?: ?string, punch_before_start_minutes?: ?int, punch_after_end_minutes?: ?int}  $attributes
     */
    public function addShiftVersion(string $companyId, string $shiftId, array $attributes): ShiftVersion
    {
        $start = $this->clock($attributes['start_time']);
        $end = $this->clock($attributes['end_time']);
        $crosses = (bool) $attributes['crosses_midnight'];
        $before = isset($attributes['punch_before_start_minutes']) ? (int) $attributes['punch_before_start_minutes'] : null;
        $after = isset($attributes['punch_after_end_minutes']) ? (int) $attributes['punch_after_end_minutes'] : null;
        $split = isset($attributes['half_split_minutes']) ? (int) $attributes['half_split_minutes'] : null;
        $from = Carbon::createFromFormat('!Y-m-d', $attributes['effective_from']);
        $to = ($attributes['effective_to'] ?? null) === null ? null : Carbon::createFromFormat('!Y-m-d', (string) $attributes['effective_to']);
        if ($crosses ? $end > $start : $end <= $start) {
            throw ValidationException::withMessages([
                'end_time' => $crosses
                    ? 'A shift that crosses midnight must end at or before its start time on the next day.'
                    : 'The end time must be after the start time. Mark the shift as crossing midnight if it ends the next day.',
            ]);
        }
        if ($to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages([
                'effective_to' => 'The version must end on or after its first day.',
            ]);
        }
        if (($before !== null || $after !== null) && ($before ?? 0) + ($after ?? 0) + $this->durationMinutes($start, $end, $crosses) >= 1440) {
            throw ValidationException::withMessages([
                'punch_before_start_minutes' => 'The punch window, including both margins, must be shorter than 24 hours so it cannot reach the next day\'s window.',
            ]);
        }
        if ($split !== null && ($split <= 0 || $split >= $this->durationMinutes($start, $end, $crosses))) {
            throw ValidationException::withMessages([
                'half_split_minutes' => 'The half-day split must fall strictly inside the shift, after its start and before its end.',
            ]);
        }

        return $this->guarded(function () use ($companyId, $shiftId, $start, $end, $crosses, $from, $to, $before, $after, $split): ShiftVersion {
            $shift = Shift::query()->where('company_id', $companyId)->where('id', $shiftId)->lockForUpdate()->first();
            if (! $shift instanceof Shift) {
                throw ValidationException::withMessages(['shift_id' => 'This shift does not belong to the active company.']);
            }
            AttendanceLocks::periodsShared($companyId);
            $this->assertNoFinalizedPeriod($companyId, $from, $to);
            // B4 (ATT-WINDOW-02B-1): checked under the shared period lock, so a concurrent
            // default change (exclusive lock) is entirely before or after this check.
            app(PunchWindowDefaultRegistry::class)->assertCovers($companyId, new ShiftVersion([
                'start_time' => $start,
                'end_time' => $end,
                'crosses_midnight' => $crosses,
                'punch_before_start_minutes' => $before,
                'punch_after_end_minutes' => $after,
            ]), $from, $to);

            $versions = ShiftVersion::query()
                ->where('company_id', $companyId)
                ->where('shift_id', $shift->id)
                ->orderBy('effective_from')
                ->lockForUpdate()
                ->get();
            $toClose = null;
            foreach ($versions as $version) {
                if (! $this->overlaps($version, $from, $to)) {
                    continue;
                }
                $closable = $version->effective_to === null
                    && $version->effective_from->lessThan($from)
                    && $toClose === null;
                if (! $closable) {
                    throw ValidationException::withMessages([
                        'effective_from' => 'This version overlaps the version from '.$version->effective_from->toDateString().' to '.($version->effective_to?->toDateString() ?? 'open').'.',
                    ]);
                }
                $toClose = $version;
            }

            if ($toClose instanceof ShiftVersion) {
                $usedFromNewStart = AttendanceDayResultVersion::query()
                    ->where('company_id', $companyId)
                    ->where('shift_version_id', $toClose->id)
                    ->whereDate('work_date', '>=', $from->toDateString())
                    ->exists();
                if ($usedFromNewStart) {
                    throw ValidationException::withMessages([
                        'effective_from' => 'Attendance has already been calculated on or after '.$from->toDateString().' with the current version. Choose a later start date.',
                    ]);
                }
                $toClose->effective_to = $from->copy()->subDay();
                $toClose->save();
                $this->audit($companyId, AuditEvent::SUBJECT_SHIFT_VERSION, $toClose->id, AuditEvent::ACTION_SHIFT_VERSION_CLOSED, ['effective_to' => null], ['effective_to' => $toClose->effective_to->toDateString()]);
            }

            $version = ShiftVersion::query()->create([
                'company_id' => $companyId,
                'shift_id' => $shift->id,
                'start_time' => $start,
                'end_time' => $end,
                'crosses_midnight' => $crosses,
                'effective_from' => $from->toDateString(),
                'effective_to' => $to?->toDateString(),
                'punch_before_start_minutes' => $before,
                'punch_after_end_minutes' => $after,
                'half_split_minutes' => $split,
            ]);
            $this->audit($companyId, AuditEvent::SUBJECT_SHIFT_VERSION, $version->id, AuditEvent::ACTION_SHIFT_VERSION_ADDED, null, $this->versionRow($version->fresh()));

            return $version;
        });
    }

    public function assignDefaultShift(string $companyId, string $employeeId, string $shiftId): ShiftAssignmentCandidate
    {
        return $this->guarded(function () use ($companyId, $employeeId, $shiftId): ShiftAssignmentCandidate {
            $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->lockForUpdate()->first();
            if (! $employee instanceof Employee) {
                throw ValidationException::withMessages(['employee_id' => 'This employee does not belong to the active company.']);
            }
            AttendanceLocks::periodsShared($companyId);
            $shift = Shift::query()->where('company_id', $companyId)->where('id', $shiftId)->first();
            if (! $shift instanceof Shift) {
                throw ValidationException::withMessages(['shift_id' => 'This shift does not belong to the active company.']);
            }
            $current = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employee->id)
                ->where('candidate_kind', 'default')
                ->whereNull('effective_from')
                ->lockForUpdate()
                ->first();
            if ($current instanceof ShiftAssignmentCandidate && $current->shift_id === $shift->id) {
                return $current;
            }
            $previousShiftId = $current?->shift_id;
            if ($current instanceof ShiftAssignmentCandidate) {
                $current->shift_id = $shift->id;
                $current->save();
            } else {
                $current = ShiftAssignmentCandidate::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employee->id,
                    'shift_id' => $shift->id,
                    'candidate_kind' => 'default',
                ]);
            }
            $this->audit($companyId, AuditEvent::SUBJECT_SHIFT_ASSIGNMENT, $current->id, AuditEvent::ACTION_DEFAULT_SHIFT_ASSIGNED, ['employee_id' => $employee->id, 'shift_id' => $previousShiftId], ['employee_id' => $employee->id, 'shift_id' => $shift->id]);

            return $current;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guarded(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback) {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                return $callback();
            });
        } catch (QueryException $exception) {
            $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
            if (in_array($sqlState, ['23505', '40001', '40P01'], true)) {
                throw ValidationException::withMessages([
                    'setup' => 'The attendance setup changed at the same time. Reload and try again.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * B5: the timezone is locked once any attendance result exists for the
     * company. The same condition as the attendance_policies_timezone_lock
     * database trigger; savePolicy() and the snapshot both use this helper.
     */
    private function timezoneLocked(string $companyId): bool
    {
        return AttendanceDayResult::query()->where('company_id', $companyId)->exists();
    }

    private function lockCompany(string $companyId): void
    {
        $company = Company::query()->whereKey($companyId)->lockForUpdate()->first();
        if (! $company instanceof Company) {
            throw ValidationException::withMessages(['company_id' => 'The active company does not exist.']);
        }
        // Company row first, then the shared period lock, as in CompanyCalendarRegistry.
        AttendanceLocks::periodsShared($companyId);
    }

    private function assertNoFinalizedPeriod(string $companyId, Carbon $from, ?Carbon $to): void
    {
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_end', '>=', $from->toDateString())
            ->when($to !== null, fn ($query) => $query->whereDate('period_start', '<=', $to->toDateString()))
            ->exists();
        if ($finalized) {
            throw ValidationException::withMessages([
                'effective_from' => 'These dates fall inside a finalized attendance period. Reopen the period before changing its shifts.',
            ]);
        }
    }

    private function overlaps(ShiftVersion $version, Carbon $from, ?Carbon $to): bool
    {
        $startsBeforeNewEnds = $to === null || ! $version->effective_from->greaterThan($to);
        $endsAfterNewStarts = $version->effective_to === null || ! $version->effective_to->lessThan($from);

        return $startsBeforeNewEnds && $endsAfterNewStarts;
    }

    private function clock(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    private function durationMinutes(string $start, string $end, bool $crosses): int
    {
        $minutes = fn (string $clock): int => ((int) substr($clock, 0, 2)) * 60 + (int) substr($clock, 3, 2);

        return $minutes($end) - $minutes($start) + ($crosses ? 1440 : 0);
    }

    /**
     * @return list<array{employee_id: string, work_date: string, generation_kind: ?string}>
     */
    private function openCalculatedDays(string $companyId): array
    {
        $results = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('attendance_periods')
                    ->whereColumn('attendance_periods.company_id', 'attendance_day_results.company_id')
                    ->where('attendance_periods.period_state', 'finalized')
                    ->whereColumn('attendance_periods.period_start', '<=', 'attendance_day_results.work_date')
                    ->whereColumn('attendance_periods.period_end', '>=', 'attendance_day_results.work_date');
            })
            ->orderBy('work_date')
            ->get();

        return $results->map(fn (AttendanceDayResult $result): array => [
            'employee_id' => $result->employee_id,
            'work_date' => $result->work_date->toDateString(),
            'generation_kind' => null,
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $companyId, string $subjectKind, string $subjectId, string $actionKind, ?array $previous, ?array $new): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, $subjectKind, $subjectId, $actionKind, $previous, $new);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * ATT-FIX-01A (B1): the weekly-off-worked code needs a weekly-off code (as the holiday pair),
     * judged on the stored values with this request applied. A company calculating from imported
     * legacy roster windows keeps the codes its window configuration set: setup cannot change them.
     *
     * @param  array<string, mixed>  $values
     */
    private function assertNonWorkingCodes(?AttendancePolicy $policy, array $values): void
    {
        $sent = array_intersect_key($values, array_flip(self::NON_WORKING_FIELDS));
        if ($sent === []) {
            return;
        }
        if ($policy instanceof AttendancePolicy && $policy->punch_selection === 'margin_first_and_last') {
            foreach ($sent as $field => $code) {
                if ($code !== $policy->{$field}) {
                    throw ValidationException::withMessages([
                        $field => 'This company calculates attendance from imported legacy roster windows. Its weekly-off codes come from that configuration and cannot be changed here.',
                    ]);
                }
            }

            return;
        }
        $base = array_key_exists('non_working_status_code', $sent) ? $sent['non_working_status_code'] : $policy?->non_working_status_code;
        $attended = array_key_exists('non_working_attended_status_code', $sent) ? $sent['non_working_attended_status_code'] : $policy?->non_working_attended_status_code;
        if ($attended !== null && $base === null) {
            throw ValidationException::withMessages([
                'non_working_status_code' => 'Set the weekly-off status code before the weekly-off-worked status code.',
            ]);
        }
    }

    private function policyRow(AttendancePolicy $policy): array
    {
        return [
            'id' => $policy->id,
            'timezone' => $policy->timezone,
            'grace_seconds' => $policy->grace_seconds,
            'late_measured_from' => $policy->late_measured_from,
            'early_threshold_seconds' => $policy->early_threshold_seconds,
            'present_status_code' => $policy->present_status_code,
            'incomplete_status_code' => $policy->incomplete_status_code,
            'shift_winner' => $policy->shift_winner,
            'punch_selection' => $policy->punch_selection,
            'employee_future_roster_visible' => (bool) $policy->employee_future_roster_visible,
            'holiday_status_code' => $policy->holiday_status_code,
            'holiday_attended_status_code' => $policy->holiday_attended_status_code,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function versionRow(ShiftVersion $version): array
    {
        return [
            'id' => $version->id,
            'start_time' => $this->clock(substr((string) $version->start_time, 0, 8)),
            'end_time' => $this->clock(substr((string) $version->end_time, 0, 8)),
            'crosses_midnight' => (bool) $version->crosses_midnight,
            'effective_from' => $version->effective_from?->toDateString(),
            'effective_to' => $version->effective_to?->toDateString(),
            'punch_before_start_minutes' => $version->punch_before_start_minutes,
            'punch_after_end_minutes' => $version->punch_after_end_minutes,
            'half_split_minutes' => $version->half_split_minutes,
        ];
    }

    /**
     * Every company leave type with its attendance status mapping, mapped or not.
     *
     * @return list<array{leave_type_id: string, leave_type_name: string, full_day_status_code: ?string, half_day_status_code: ?string}>
     */
    public function leaveStatusCodes(string $companyId): array
    {
        $mapped = AttendanceLeaveStatusCode::query()->where('company_id', $companyId)->get()->keyBy('leave_type_id');

        return LeaveType::query()
            ->where('company_id', $companyId)
            ->orderBy('name')
            ->get()
            ->map(fn (LeaveType $type): array => [
                'leave_type_id' => $type->id,
                'leave_type_name' => $type->name,
                'full_day_status_code' => $mapped->get($type->id)?->full_day_status_code,
                'half_day_status_code' => $mapped->get($type->id)?->half_day_status_code,
            ])
            ->values()
            ->all();
    }

    /**
     * Map a leave type to the attendance status codes used on approved leave
     * days. Calculated days keep their stored status until recalculated.
     */
    public function saveLeaveStatusCode(string $companyId, string $leaveTypeId, string $fullDayStatusCode, ?string $halfDayStatusCode): AttendanceLeaveStatusCode
    {
        $full = trim($fullDayStatusCode);
        $half = $halfDayStatusCode === null || trim($halfDayStatusCode) === '' ? null : trim($halfDayStatusCode);
        if ($full === '') {
            throw ValidationException::withMessages(['full_day_status_code' => 'A full-day status code is required.']);
        }

        return $this->guarded(function () use ($companyId, $leaveTypeId, $full, $half): AttendanceLeaveStatusCode {
            $this->lockCompany($companyId);
            if (! LeaveType::query()->where('company_id', $companyId)->whereKey($leaveTypeId)->exists()) {
                throw ValidationException::withMessages(['leave_type_id' => 'This leave type does not belong to the active company.']);
            }
            $mapping = AttendanceLeaveStatusCode::query()->where('company_id', $companyId)->where('leave_type_id', $leaveTypeId)->lockForUpdate()->first();
            $previous = $mapping === null ? null : ['full_day_status_code' => $mapping->full_day_status_code, 'half_day_status_code' => $mapping->half_day_status_code];
            $next = ['full_day_status_code' => $full, 'half_day_status_code' => $half];
            if ($previous === $next) {
                return $mapping;
            }
            $actor = ['updated_by_user_id' => Auth::id()];
            if ($mapping === null) {
                $mapping = AttendanceLeaveStatusCode::query()->create(['company_id' => $companyId, 'leave_type_id' => $leaveTypeId] + $next + $actor);
            } else {
                AttendanceLeaveStatusCode::query()->where('company_id', $companyId)->where('leave_type_id', $leaveTypeId)->update($next + $actor + ['updated_at' => now()]);
                $mapping = AttendanceLeaveStatusCode::query()->where('company_id', $companyId)->where('leave_type_id', $leaveTypeId)->firstOrFail();
            }
            $this->audit($companyId, AuditEvent::SUBJECT_ATTENDANCE_LEAVE_STATUS_CODE, $leaveTypeId, AuditEvent::ACTION_ATTENDANCE_LEAVE_STATUS_CODE_SAVED, $previous, $next);

            return $mapping;
        });
    }
}
