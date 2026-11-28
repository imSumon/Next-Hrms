<?php

namespace App\Uat;

use App\Attendance\AttendancePeriodRegistry;
use App\Attendance\AttendanceSetupRegistry;
use App\Attendance\CompanyCalendarRegistry;
use App\Attendance\PunchWindowDefaultRegistry;
use App\Attendance\RosterRegistry;
use App\Audit\ConsoleProvenance;
use App\Console\LocalTestDatabaseGuard;
use App\Employees\EmployeeLinkRegistry;
use App\Employees\EmployeeRegistry;
use App\Leave\LeaveTypeRegistry;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceLeaveStatusCode;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmploymentEpisode;
use App\Models\LeaveType;
use App\Models\PunchEvent;
use App\Models\PunchIdentity;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\User;
use App\Organization\BranchRegistry;
use App\Organization\DepartmentRegistry;
use App\Organization\DesignationRegistry;
use App\Punch\PunchIdentityRegistry;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * UAT-01C: guarded, idempotent fixture loader for the Phase 1 UAT company
 * UAT-ATL. Preview is read-only. Apply runs in one database transaction,
 * through the existing domain services, acting as the UAT users whose
 * existing permissions those services' routes require. It never overwrites,
 * deletes or touches another company: an existing identical record is kept,
 * a differing one is a conflict and nothing is written.
 */
final class UatFixtureSeeder
{
    public const COMPANY_CODE = 'UAT-ATL';

    public const SOURCE_SYSTEM = 'uat_atl_garments_v1';

    public const ACTION_APPLIED = 'uat_fixture_applied';

    /**
     * Tables whose rows outside UAT-ATL must be identical before and after an apply.
     *
     * @var list<string>
     */
    private const GUARDED_TABLES = ['branches', 'departments', 'designations', 'employees', 'employment_episodes', 'company_memberships', 'attendance_policies', 'attendance_punch_window_defaults', 'shifts', 'shift_versions', 'shift_assignment_candidates', 'attendance_weekly_off_rules', 'attendance_calendar_days', 'punch_identities', 'punch_events', 'attendance_periods', 'leave_types', 'attendance_leave_status_codes', 'audit_events', 'attendance_payroll_action_grants', 'punch_recording_writers', 'leave_position_writers'];

    /** @var list<string> */
    private const SECTIONS = ['branches', 'departments', 'designations', 'employees', 'account_links', 'policies', 'punch_window_defaults', 'shifts', 'default_assignments', 'weekly_off_rules', 'calendar_days', 'cards', 'punches', 'published_roster', 'draft_roster', 'attendance_periods', 'leave_types'];

    /**
     * Refuses unless APP_ENV is local/testing and both the configured and the
     * live PostgreSQL connection are the local test database.
     */
    public function assertTarget(?string $databaseConfirmation): string
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('UAT fixtures run only when APP_ENV is local or testing.');
        }
        $refusal = LocalTestDatabaseGuard::adminRefusal($databaseConfirmation);
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
        $meta = DB::selectOne('SELECT current_database() AS db, inet_server_addr()::text AS addr');
        if ($meta === null || ! LocalTestDatabaseGuard::accepts($meta->db ?? null, isset($meta->addr) ? (string) $meta->addr : null)) {
            throw new RuntimeException('Refusing to run: the live connection is not the local '.LocalTestDatabaseGuard::DATABASE.'.');
        }

        return (string) $meta->db;
    }

    public function company(?string $code): Company
    {
        if ($code !== self::COMPANY_CODE) {
            throw new RuntimeException('UAT fixtures may only target --company='.self::COMPANY_CODE.'.');
        }
        $company = Company::query()->where('company_code', self::COMPANY_CODE)->first();
        if (! $company instanceof Company || $company->getAttribute('source_system') !== UatProvisioner::SOURCE_SYSTEM || $company->status !== 'Active') {
            throw new RuntimeException('The company '.self::COMPANY_CODE.' must exist as an active Phase 1 UAT company (source_system '.UatProvisioner::SOURCE_SYSTEM.'). Nothing was changed.');
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    public function loadManifest(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('The fixture manifest was not found.');
        }
        $manifest = require $path;
        if (! is_array($manifest) || ($manifest['source_system'] ?? null) !== self::SOURCE_SYSTEM || ($manifest['company_code'] ?? null) !== self::COMPANY_CODE || ($manifest['timezone'] ?? null) !== 'Asia/Dhaka') {
            throw new RuntimeException('The manifest must be the '.self::SOURCE_SYSTEM.' manifest for '.self::COMPANY_CODE.' in Asia/Dhaka.');
        }
        array_walk_recursive($manifest, function ($value, $key): void {
            if (is_string($key) && preg_match('/pass|secret|token|credential/i', $key)) {
                throw new RuntimeException('The manifest must not contain credentials.');
            }
        });
        $this->validate($manifest);

        return $manifest;
    }

    /**
     * Read-only plan: per section, how many records would be created, already
     * exist identically, or conflict with existing data.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{sections: array<string, array{create: int, exists: int, conflict: int}>, conflicts: list<string>}
     */
    public function plan(array $manifest, Company $company): array
    {
        $sections = array_fill_keys(self::SECTIONS, ['create' => 0, 'exists' => 0, 'conflict' => 0]);
        $conflicts = [];
        foreach ($this->checks($manifest, $company) as [$section, $state, $message]) {
            $sections[$section][$state]++;
            if ($state === 'conflict') {
                $conflicts[] = $message;
            }
        }

        return ['sections' => $sections, 'conflicts' => $conflicts];
    }

    /**
     * Applies the missing records in one transaction. Refuses when anything
     * conflicts, when an acting user lacks the permission its step needs, or
     * when a record outside UAT-ATL changed.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{created: int, existing: int, sections: array<string, array{create: int, exists: int, conflict: int}>}
     */
    public function apply(array $manifest, Company $company, string $operator, string $reason): array
    {
        $operator = trim($operator);
        $reason = trim($reason);
        if ($operator === '' || $reason === '') {
            throw new RuntimeException('Applying a UAT fixture needs --operator and --reason.');
        }
        $actors = $this->actors($manifest, $company);
        $plan = $this->plan($manifest, $company);
        if ($plan['conflicts'] !== []) {
            throw new RuntimeException(count($plan['conflicts']).' fixture record(s) conflict with existing data. Nothing was written. First: '.$plan['conflicts'][0]);
        }
        $created = array_sum(array_column($plan['sections'], 'create'));
        $existing = array_sum(array_column($plan['sections'], 'exists'));
        if ($created === 0) {
            return ['created' => 0, 'existing' => $existing, 'sections' => $plan['sections']];
        }

        try {
            DB::transaction(function () use ($manifest, $company, $actors, $operator, $reason, $plan): void {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', ['uat-fixture|'.$company->id]);
                $before = $this->fingerprint($company->id);
                $this->write($manifest, $company, $actors);
                if ($this->fingerprint($company->id) !== $before) {
                    throw new RuntimeException('A record outside '.self::COMPANY_CODE.' changed during the fixture apply. Nothing was written.');
                }
                $after = $this->plan($manifest, $company);
                if ($after['conflicts'] !== [] || array_sum(array_column($after['sections'], 'create')) !== 0) {
                    throw new RuntimeException('The fixture did not reach its planned state. Nothing was written.');
                }
                AuditEvent::query()->create([
                    'company_id' => $company->id,
                    'subject_kind' => 'uat_fixture',
                    'subject_id' => (string) $company->id,
                    'action_kind' => self::ACTION_APPLIED,
                    'acting_user_id' => null,
                    'acted_at' => now(),
                    'previous_value' => null,
                    'new_value' => [
                        'source_system' => self::SOURCE_SYSTEM,
                        'company_code' => self::COMPANY_CODE,
                        'created' => array_map(fn (array $section): int => $section['create'], $plan['sections']),
                        'operator' => $operator,
                    ] + ConsoleProvenance::context('hrms:uat-seed-data'),
                    'reason' => 'UAT fixture by '.$operator.': '.$reason,
                ]);
            });
        } finally {
            Auth::forgetUser();
        }

        return ['created' => $created, 'existing' => $existing, 'sections' => $plan['sections']];
    }

    /**
     * A hash of every non-UAT-ATL row in the tables the fixture can write, and of all users and companies.
     */
    public function fingerprint(string $companyId): string
    {
        $hashes = [];
        foreach (self::GUARDED_TABLES as $table) {
            $hashes[] = (string) DB::selectOne("SELECT md5(coalesce(string_agg(row_to_json(t)::text, ',' ORDER BY row_to_json(t)::text), '')) AS h FROM \"{$table}\" t WHERE t.company_id <> ?", [$companyId])->h;
        }
        foreach (['users', 'companies'] as $table) {
            $hashes[] = (string) DB::selectOne("SELECT md5(coalesce(string_agg(row_to_json(t)::text, ',' ORDER BY t.id), '')) AS h FROM \"{$table}\" t")->h;
        }

        return md5(implode('|', $hashes));
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validate(array $manifest): void
    {
        foreach (['actors', 'branches', 'departments', 'designations', 'employees', 'policy', 'punch_window_default', 'shifts', 'calendar', 'card_effective_from', 'punch_source_name', 'punches', 'roster', 'attendance_period', 'leave_types', 'expected_counts'] as $key) {
            if (! array_key_exists($key, $manifest)) {
                throw new RuntimeException('The manifest is missing '.$key.'.');
            }
        }
        foreach ($manifest['actors'] as $email) {
            if (preg_match(UatProvisioner::EMAIL_PATTERN, (string) $email) !== 1) {
                throw new RuntimeException('Every acting user must be a Phase 1 UAT account.');
            }
        }
        $unique = function (array $values, string $what): void {
            if (count($values) !== count(array_unique($values))) {
                throw new RuntimeException('Duplicate '.$what.' in the manifest.');
            }
        };
        $departments = array_column($manifest['departments'], 'code');
        $unique($departments, 'department codes');
        $unique(array_column($manifest['designations'], 'code'), 'designation codes');
        $unique(array_column($manifest['branches'], 'code'), 'branch codes');
        $codes = array_column($manifest['employees'], 'code');
        $unique($codes, 'employee codes');
        $unique(array_column($manifest['employees'], 'card'), 'cards');
        $accounts = array_values(array_filter(array_column($manifest['employees'], 'account')));
        $unique($accounts, 'linked accounts');
        $shiftKeys = array_keys($manifest['shifts']);
        $unique(array_column($manifest['shifts'], 'name'), 'shift names');
        foreach ($manifest['employees'] as $employee) {
            if (! in_array($employee['department'], $departments, true) || ! in_array($employee['default_shift'], $shiftKeys, true)) {
                throw new RuntimeException('Employee '.$employee['code'].' names an unknown department or shift.');
            }
            if ($employee['account'] !== null && preg_match('/^uat\.e0[1-5]@example\.test$/', $employee['account']) !== 1) {
                throw new RuntimeException('Only the UAT employee accounts E01-E05 may be linked.');
            }
        }
        $cards = array_column($manifest['employees'], 'card', 'code');
        $unique(array_column($manifest['punches'], 'source_event_id'), 'punch source event ids');
        $unique(array_map(fn (array $punch): string => $punch['card'].'|'.$punch['event_at'], $manifest['punches']), 'punches for the same card and time');
        foreach ($manifest['punches'] as $punch) {
            if (preg_match('/^uat-atl-v1:evt:\d{4}$/', $punch['source_event_id']) !== 1 || ($cards[$punch['employee']] ?? null) !== $punch['card']
                || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+06:00$/', $punch['event_at']) !== 1) {
                throw new RuntimeException('Punch '.$punch['source_event_id'].' is not a valid fixture punch.');
            }
        }
        $rosterKeys = [];
        foreach (['published', 'drafts'] as $kind) {
            foreach ($manifest['roster'][$kind] as $entry) {
                if (! in_array($entry['employee'], $codes, true) || ($entry['shift'] !== null && ! in_array($entry['shift'], $shiftKeys, true)) || ($kind === 'published' && $entry['shift'] === null)) {
                    throw new RuntimeException('Roster entry '.$entry['employee'].' '.$entry['date'].' is not valid.');
                }
                $rosterKeys[] = $entry['employee'].'|'.$entry['date'];
            }
        }
        $unique($rosterKeys, 'roster entries for one employee and date');
        $actual = [
            'branches' => count($manifest['branches']), 'departments' => count($manifest['departments']), 'designations' => count($manifest['designations']),
            'employees' => count($manifest['employees']), 'episodes' => count($manifest['employees']), 'account_links' => count($accounts),
            'policies' => 1, 'punch_window_defaults' => 1, 'shifts' => count($manifest['shifts']), 'default_assignments' => count($manifest['employees']),
            'weekly_off_rules' => count($manifest['calendar']['weekly_off_rules']), 'calendar_days' => count($manifest['calendar']['days']), 'cards' => count($manifest['employees']),
            'punches' => count($manifest['punches']), 'published_roster' => count($manifest['roster']['published']), 'draft_roster' => count($manifest['roster']['drafts']),
            'attendance_periods' => 1, 'leave_types' => count($manifest['leave_types']),
        ];
        if ($actual !== $manifest['expected_counts']) {
            throw new RuntimeException('The manifest record counts do not match its expected_counts.');
        }
    }

    /**
     * The acting UAT users and the permissions their steps need, checked like the routes do.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{hr: User, operator: User, payroll: User}
     */
    private function actors(array $manifest, Company $company): array
    {
        $actors = [];
        foreach (['hr', 'operator', 'payroll'] as $key) {
            $user = User::query()->whereRaw('lower(email) = ?', [strtolower((string) $manifest['actors'][$key])])->first();
            $membership = $user ? CompanyMembership::query()->where('user_id', $user->id)->where('company_id', $company->id)->where('status', 'active')->first() : null;
            if (! $user instanceof User || ! $membership instanceof CompanyMembership) {
                throw new RuntimeException('The acting user '.$manifest['actors'][$key].' needs an active membership in '.self::COMPANY_CODE.'.');
            }
            $actors[$key] = ['user' => $user, 'membership' => $membership];
        }
        $grant = fn (User $user, string $action): bool => DB::table('attendance_payroll_action_grants')->where('user_id', $user->id)->where('company_id', $company->id)->where('action_key', $action)->exists();
        $writer = fn (User $user, string $table): bool => DB::table($table)->where('user_id', $user->id)->where('company_id', $company->id)->exists();
        $hr = $actors['hr'];
        $missing = array_keys(array_filter([
            'manage employees' => ! $hr['membership']->can_manage_employees,
            'manage organization masters' => ! $hr['membership']->can_manage_organization_masters,
            'manage_attendance_setup' => ! $grant($hr['user'], AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP),
            'manage_roster' => ! $grant($hr['user'], AttendancePayrollActionGrant::MANAGE_ROSTER),
            'leave position writer' => ! $writer($hr['user'], 'leave_position_writers'),
            'punch recording writer (operator)' => ! $writer($actors['operator']['user'], 'punch_recording_writers'),
            'finalize_attendance_period (payroll)' => ! $grant($actors['payroll']['user'], AttendancePayrollActionGrant::FINALIZE_PERIOD),
        ]));
        if ($missing !== []) {
            throw new RuntimeException('The acting UAT users lack existing permissions: '.implode(', ', $missing).'. No permission is added by fixtures.');
        }

        return ['hr' => $actors['hr']['user'], 'operator' => $actors['operator']['user'], 'payroll' => $actors['payroll']['user']];
    }

    /**
     * Every fixture record with its state against the database.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function checks(array $manifest, Company $company): array
    {
        $cid = $company->id;
        $out = [];
        $state = function (string $section, ?bool $identical, string $label) use (&$out): void {
            $out[] = [$section, $identical === null ? 'create' : ($identical ? 'exists' : 'conflict'), $section.': '.$label.' already exists with different values.'];
        };

        foreach ([['branches', Branch::class], ['departments', Department::class], ['designations', Designation::class]] as [$section, $model]) {
            foreach ($manifest[$section] as $row) {
                $record = $model::query()->where('company_id', $cid)->where('code', $row['code'])->first();
                $state($section, $record === null ? null : ($record->name === $row['name'] && $record->status === 'Active'), $row['code']);
            }
        }

        $departmentIds = Department::query()->where('company_id', $cid)->pluck('id', 'code');
        $employees = Employee::query()->where('company_id', $cid)->whereIn('employee_code', array_column($manifest['employees'], 'code'))->get()->keyBy('employee_code');
        foreach ($manifest['employees'] as $row) {
            $employee = $employees->get($row['code']);
            $identical = $employee === null ? null : ($employee->display_name === $row['name']
                && $employee->department_id === ($departmentIds[$row['department']] ?? false)
                && EmploymentEpisode::query()->where('employee_id', $employee->id)->where('episode_status', 'Open')->whereDate('joining_date', $row['joining_date'])->exists());
            $state('employees', $identical, $row['code']);

            if ($row['account'] !== null) {
                $membership = CompanyMembership::query()->where('company_id', $cid)->whereIn('user_id', User::query()->whereRaw('lower(email) = ?', [$row['account']])->select('id'))->first();
                if (! $membership instanceof CompanyMembership) {
                    $out[] = ['account_links', 'conflict', 'account_links: '.$row['account'].' has no membership in '.self::COMPANY_CODE.'.'];
                } else {
                    $state('account_links', $membership->employee_id === null ? null : ($employee !== null && $membership->employee_id === $employee->id), $row['account']);
                }
            }
        }

        $policy = AttendancePolicy::query()->where('company_id', $cid)->first();
        $p = $manifest['policy'];
        $state('policies', $policy === null ? null : ($policy->timezone === $p['timezone'] && (int) $policy->grace_seconds === $p['grace_seconds'] && $policy->late_measured_from === $p['late_measured_from']
            && (int) $policy->early_threshold_seconds === $p['early_threshold_seconds'] && $policy->present_status_code === $p['present_status_code'] && $policy->incomplete_status_code === $p['incomplete_status_code']
            && $policy->holiday_status_code === $p['holiday_status_code'] && $policy->holiday_attended_status_code === $p['holiday_attended_status_code'] && $policy->shift_winner === $p['shift_winner']
            && $policy->punch_selection === 'first_and_last'), 'attendance policy');

        $w = $manifest['punch_window_default'];
        $defaults = AttendancePunchWindowDefault::query()->where('company_id', $cid)->get();
        $match = $defaults->first(fn (AttendancePunchWindowDefault $d): bool => $d->effective_from->toDateString() === $w['effective_from']);
        $state('punch_window_defaults', $defaults->isEmpty() ? null : ($defaults->count() === 1 && $match !== null && substr((string) $match->opens_at, 0, 5) === $w['opens_at']
            && substr((string) $match->closes_at, 0, 5) === $w['closes_at'] && (bool) $match->closes_next_day === $w['closes_next_day'] && $match->effective_to === null), 'company punch time range');

        $shiftIds = [];
        foreach ($manifest['shifts'] as $key => $row) {
            $shift = Shift::query()->where('company_id', $cid)->whereRaw('lower(btrim(name)) = lower(?)', [$row['name']])->with('versions')->first();
            $shiftIds[$key] = $shift?->id;
            $state('shifts', $shift === null ? null : ($shift->versions->count() === 1 && substr((string) $shift->versions[0]->start_time, 0, 5) === $row['start'] && substr((string) $shift->versions[0]->end_time, 0, 5) === $row['end']
                && (bool) $shift->versions[0]->crosses_midnight === $row['crosses_midnight'] && $shift->versions[0]->punch_before_start_minutes === $row['before'] && $shift->versions[0]->punch_after_end_minutes === $row['after']
                && $shift->versions[0]->effective_from->toDateString() === $row['effective_from'] && $shift->versions[0]->effective_to === null), $row['name']);
        }

        foreach ($manifest['employees'] as $row) {
            $employee = $employees->get($row['code']);
            $assignment = $employee ? ShiftAssignmentCandidate::query()->where('company_id', $cid)->where('employee_id', $employee->id)->where('candidate_kind', 'default')->get() : collect();
            $state('default_assignments', $assignment->isEmpty() ? null : ($assignment->count() === 1 && $assignment[0]->effective_from === null && $assignment[0]->shift_id === $shiftIds[$row['default_shift']]), $row['code']);
        }

        foreach ($manifest['calendar']['weekly_off_rules'] as $rule) {
            $rules = AttendanceWeeklyOffRule::query()->where('company_id', $cid)->where('weekday', $rule['weekday'])->get();
            $state('weekly_off_rules', $rules->isEmpty() ? null : ($rules->count() === 1 && $rules[0]->effective_from->toDateString() === $rule['effective_from'] && $rules[0]->effective_to === null), 'weekday '.$rule['weekday']);
        }
        foreach ($manifest['calendar']['days'] as $day) {
            $existing = AttendanceCalendarDay::query()->where('company_id', $cid)->whereDate('calendar_date', $day['date'])->first();
            $state('calendar_days', $existing === null ? null : ($existing->day_kind === $day['kind'] && $existing->name === $day['name']), $day['date']);
        }

        $from = Carbon::parse($manifest['card_effective_from']);
        foreach ($manifest['employees'] as $row) {
            $identities = PunchIdentity::query()->where('company_id', $cid)->where('identity_value', $row['card'])->get();
            $employee = $employees->get($row['code']);
            $state('cards', $identities->isEmpty() ? null : ($identities->count() === 1 && $employee !== null && $identities[0]->employee_id === $employee->id && $identities[0]->effective_from->equalTo($from) && $identities[0]->effective_to === null), $row['card']);
        }

        $events = PunchEvent::query()->where('company_id', $cid)->where('source_name', $manifest['punch_source_name'])->whereIn('source_event_id', array_column($manifest['punches'], 'source_event_id'))->with('identity')->get()->keyBy('source_event_id');
        foreach ($manifest['punches'] as $punch) {
            $event = $events->get($punch['source_event_id']);
            $state('punches', $event === null ? null : ($event->identity?->identity_value === $punch['card'] && $event->event_at->equalTo(Carbon::parse($punch['event_at']))), $punch['source_event_id']);
        }

        foreach (['published' => 'published_roster', 'drafts' => 'draft_roster'] as $kind => $section) {
            foreach ($manifest['roster'][$kind] as $entry) {
                $employee = $employees->get($entry['employee']);
                $existing = $employee ? ShiftAssignmentCandidate::query()->where('company_id', $cid)->where('employee_id', $employee->id)->where('candidate_kind', 'roster')->whereDate('roster_work_date', $entry['date'])->first() : null;
                $state($section, $existing === null ? null : ($existing->roster_state === ($kind === 'published' ? 'published' : 'draft')
                    && ($existing->roster_entry_kind ?? 'shift') === ($entry['shift'] === null ? 'off' : 'shift')
                    && $existing->shift_id === ($entry['shift'] === null ? null : $shiftIds[$entry['shift']])), $entry['employee'].' '.$entry['date']);
            }
        }

        $period = $manifest['attendance_period'];
        $periods = AttendancePeriod::query()->where('company_id', $cid)->whereDate('period_start', '<=', $period['end'])->whereDate('period_end', '>=', $period['start'])->get();
        $state('attendance_periods', $periods->isEmpty() ? null : ($periods->count() === 1 && $periods[0]->period_start->toDateString() === $period['start'] && $periods[0]->period_end->toDateString() === $period['end']), $period['start'].' to '.$period['end']);

        foreach ($manifest['leave_types'] as $row) {
            $type = LeaveType::query()->where('company_id', $cid)->whereRaw('lower(btrim(name)) = lower(?)', [$row['name']])->first();
            $code = $type ? AttendanceLeaveStatusCode::query()->where('company_id', $cid)->where('leave_type_id', $type->id)->first() : null;
            $state('leave_types', $type === null ? null : ($type->status === 'Active' && $code !== null && $code->full_day_status_code === $row['full_day_status_code'] && $code->half_day_status_code === $row['half_day_status_code']), $row['name']);
        }

        return $out;
    }

    /**
     * Creates the missing records in dependency order through the existing services.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array{hr: User, operator: User, payroll: User}  $actors
     */
    private function write(array $manifest, Company $company, array $actors): void
    {
        $cid = $company->id;
        Auth::setUser($actors['hr']);
        foreach ([['branches', Branch::class, BranchRegistry::class], ['departments', Department::class, DepartmentRegistry::class], ['designations', Designation::class, DesignationRegistry::class]] as [$section, $model, $registry]) {
            foreach ($manifest[$section] as $row) {
                if (! $model::query()->where('company_id', $cid)->where('code', $row['code'])->exists()) {
                    app($registry)->create($cid, ['code' => $row['code'], 'name' => $row['name'], 'status' => 'Active']);
                }
            }
        }
        $departmentIds = Department::query()->where('company_id', $cid)->pluck('id', 'code');
        foreach ($manifest['employees'] as $row) {
            $employee = Employee::query()->where('company_id', $cid)->where('employee_code', $row['code'])->first()
                ?? app(EmployeeRegistry::class)->create($cid, ['employee_code' => $row['code'], 'display_name' => $row['name']], ['joining_date' => $row['joining_date'], 'episode_status' => 'Open', 'last_working_date' => null]);
            if ($employee->department_id === null) {
                app(EmployeeLinkRegistry::class)->setDepartment($cid, $employee->id, $departmentIds[$row['department']]);
            }
            if ($row['account'] !== null) {
                $membership = CompanyMembership::query()->where('company_id', $cid)->whereIn('user_id', User::query()->whereRaw('lower(email) = ?', [$row['account']])->select('id'))->firstOrFail();
                if ($membership->employee_id === null) {
                    app(EmployeeLinkRegistry::class)->linkMember($cid, $membership->id, $employee->id);
                }
            }
        }

        $setup = app(AttendanceSetupRegistry::class);
        if (! AttendancePolicy::query()->where('company_id', $cid)->exists()) {
            $setup->savePolicy($cid, array_diff_key($manifest['policy'], ['shift_winner' => true]));
            $setup->saveScheduleRule($cid, $manifest['policy']['shift_winner'], false, false);
        }
        $shiftIds = [];
        foreach ($manifest['shifts'] as $key => $row) {
            $shift = Shift::query()->where('company_id', $cid)->whereRaw('lower(btrim(name)) = lower(?)', [$row['name']])->first() ?? $setup->createShift($cid, $row['name']);
            if (! $shift->versions()->exists()) {
                $setup->addShiftVersion($cid, $shift->id, ['start_time' => $row['start'], 'end_time' => $row['end'], 'crosses_midnight' => $row['crosses_midnight'], 'effective_from' => $row['effective_from'], 'effective_to' => null, 'punch_before_start_minutes' => $row['before'], 'punch_after_end_minutes' => $row['after'], 'half_split_minutes' => null]);
            }
            $shiftIds[$key] = $shift->id;
        }
        if (! AttendancePunchWindowDefault::query()->where('company_id', $cid)->exists()) {
            $w = $manifest['punch_window_default'];
            app(PunchWindowDefaultRegistry::class)->add($cid, ['opens_at' => $w['opens_at'], 'closes_at' => $w['closes_at'], 'closes_next_day' => $w['closes_next_day'], 'effective_from' => $w['effective_from']], false);
        }
        $employees = Employee::query()->where('company_id', $cid)->whereIn('employee_code', array_column($manifest['employees'], 'code'))->get()->keyBy('employee_code');
        foreach ($manifest['employees'] as $row) {
            if (! ShiftAssignmentCandidate::query()->where('company_id', $cid)->where('employee_id', $employees[$row['code']]->id)->where('candidate_kind', 'default')->exists()) {
                $setup->assignDefaultShift($cid, $employees[$row['code']]->id, $shiftIds[$row['default_shift']]);
            }
        }
        $calendar = app(CompanyCalendarRegistry::class);
        foreach ($manifest['calendar']['weekly_off_rules'] as $rule) {
            if (! AttendanceWeeklyOffRule::query()->where('company_id', $cid)->where('weekday', $rule['weekday'])->exists()) {
                $calendar->addRule($cid, $rule['weekday'], $rule['effective_from'], null, false);
            }
        }
        foreach ($manifest['calendar']['days'] as $day) {
            $calendar->saveDay($cid, $day['date'], $day['kind'], $day['name'], false);
        }
        foreach ($manifest['leave_types'] as $row) {
            $type = LeaveType::query()->where('company_id', $cid)->whereRaw('lower(btrim(name)) = lower(?)', [$row['name']])->first() ?? app(LeaveTypeRegistry::class)->create($cid, $row['name'], 'Active');
            if (! AttendanceLeaveStatusCode::query()->where('company_id', $cid)->where('leave_type_id', $type->id)->exists()) {
                $setup->saveLeaveStatusCode($cid, $type->id, $row['full_day_status_code'], $row['half_day_status_code']);
            }
        }

        Auth::setUser($actors['operator']);
        foreach ($manifest['employees'] as $row) {
            if (! PunchIdentity::query()->where('company_id', $cid)->where('identity_value', $row['card'])->exists()) {
                app(PunchIdentityRegistry::class)->register($cid, $employees[$row['code']]->id, $row['card'], $manifest['card_effective_from'], null, 'UAT fixture '.self::SOURCE_SYSTEM);
            }
        }
        $recorded = PunchEvent::query()->where('company_id', $cid)->where('source_name', $manifest['punch_source_name'])->pluck('source_event_id')->flip();
        foreach ($manifest['punches'] as $punch) {
            if (! $recorded->has($punch['source_event_id'])) {
                app(PunchRecordingRegistry::class)->record($cid, ['employee_id' => $employees[$punch['employee']]->id, 'identity_value' => $punch['card'], 'source_name' => $manifest['punch_source_name'], 'event_at' => $punch['event_at'], 'source_event_id' => $punch['source_event_id']]);
            }
        }

        Auth::setUser($actors['hr']);
        $roster = app(RosterRegistry::class);
        foreach (['published', 'drafts'] as $kind) {
            $entries = [];
            foreach ($manifest['roster'][$kind] as $entry) {
                $employeeId = $employees[$entry['employee']]->id;
                if (! ShiftAssignmentCandidate::query()->where('company_id', $cid)->where('employee_id', $employeeId)->where('candidate_kind', 'roster')->whereDate('roster_work_date', $entry['date'])->exists()) {
                    $entries[] = ['employee_id' => $employeeId, 'work_date' => $entry['date'], 'kind' => $entry['shift'] === null ? 'off' : 'shift', 'shift_id' => $entry['shift'] === null ? null : $shiftIds[$entry['shift']]];
                }
            }
            if ($entries === []) {
                continue;
            }
            $saved = $roster->saveDrafts($cid, $entries);
            if ($saved['skipped'] !== []) {
                throw new RuntimeException('A roster entry could not be saved: '.$saved['skipped'][0]['reason']);
            }
            if ($kind === 'published') {
                $published = $roster->publish($cid, array_column($saved['saved'], 'id'), false);
                if ($published['skipped'] !== []) {
                    throw new RuntimeException('A roster entry could not be published: '.$published['skipped'][0]['reason']);
                }
            }
        }

        Auth::setUser($actors['payroll']);
        $period = $manifest['attendance_period'];
        if (! AttendancePeriod::query()->where('company_id', $cid)->whereDate('period_start', $period['start'])->whereDate('period_end', $period['end'])->exists()) {
            app(AttendancePeriodRegistry::class)->open($cid, $period['start'], $period['end']);
        }
    }
}
