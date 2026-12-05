<?php

namespace Tests\Feature;

use App\Attendance\AttendanceLocks;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-ROSTER-01 Slice A on synthetic data: effective-dated assignments,
 * departments, member-employee links and the schedule rule.
 */
class RosterAssignmentTest extends EmployeeDatabaseTestCase
{
    public function test_bulk_assignment_skips_overlaps_and_audits_each_created_assignment(): void
    {
        $company = $this->company('Synthetic Roster Bulk');
        $this->manager($company);
        [$first, $second, $third] = [$this->employee($company, 'RB-1'), $this->employee($company, 'RB-2'), $this->employee($company, 'RB-3')];
        $general = $this->shift($company, 'General', '09:00', '18:00', false);

        $this->postJson('/api/roster/assignments', ['employee_ids' => [$first->id], 'shift_id' => $general->id, 'effective_from' => '2026-09-01', 'effective_to' => '2026-09-30'])->assertCreated();
        $bulk = $this->postJson('/api/roster/assignments', [
            'employee_ids' => [$first->id, $second->id, $third->id],
            'shift_id' => $general->id,
            'effective_from' => '2026-09-15',
        ])->assertCreated();

        $this->assertEqualsCanonicalizing([$second->id, $third->id], collect($bulk->json('assigned'))->pluck('employee_id')->all());
        $this->assertSame($first->id, $bulk->json('skipped.0.employee_id'));
        $this->assertStringContainsString('Overlaps the assignment from 2026-09-01 to 2026-09-30', $bulk->json('skipped.0.reason'));
        $this->assertSame(1, ShiftAssignmentCandidate::query()->where('employee_id', $first->id)->count());
        $this->assertSame(3, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_SHIFT_ASSIGNMENT_CREATED)->count());

        $this->postJson('/api/roster/assignments', ['employee_ids' => [$first->id], 'shift_id' => $general->id, 'effective_from' => '2026-10-01'])->assertCreated();
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$first->id], 'shift_id' => $general->id, 'effective_from' => '2026-09-10', 'effective_to' => '2026-09-05'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
    }

    public function test_attendance_uses_the_dated_assignment_in_force_and_falls_back_to_the_undated_default(): void
    {
        $company = $this->company('Synthetic Roster Dated');
        $this->manager($company);
        $employee = $this->employee($company, 'RD-1');
        $this->policy($company);
        $general = $this->shift($company, 'General', '09:00', '18:00', false);
        $late = $this->shift($company, 'Late', '11:00', '20:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $late->id, 'effective_from' => '2026-09-10', 'effective_to' => '2026-09-20'])->assertCreated();
        foreach (['2026-09-05T11:10:00+06:00', '2026-09-05T20:00:00+06:00', '2026-09-12T11:10:00+06:00', '2026-09-12T20:00:00+06:00'] as $at) {
            $this->punch($company, $employee, $at);
        }

        $before = $this->calculate($employee, '2026-09-05');
        $during = $this->calculate($employee, '2026-09-12');

        $this->assertSame($this->versionOf($general), $before['shift_version_id']);
        $this->assertSame(7800, $before['late_seconds']);
        $this->assertSame($this->versionOf($late), $during['shift_version_id']);
        $this->assertSame(600, $during['late_seconds']);
    }

    public function test_finalized_periods_are_refused_and_calculated_open_days_need_explicit_confirmation(): void
    {
        $company = $this->company('Synthetic Roster Impact');
        $user = $this->manager($company);
        $employee = $this->employee($company, 'RI-1');
        $this->policy($company);
        $general = $this->shift($company, 'General', '09:00', '18:00', false);
        $late = $this->shift($company, 'Late', '11:00', '20:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);
        $this->punch($company, $employee, '2026-09-08T09:00:00+06:00');
        $this->calculate($employee, '2026-09-08');
        AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => $user->id, 'finalized_at' => now()]);

        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $late->id, 'effective_from' => '2026-08-25'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
        $impact = $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $late->id, 'effective_from' => '2026-09-01'])
            ->assertStatus(409)
            ->assertJsonPath('requires_confirmation', true);
        $this->assertSame([['employee_id' => $employee->id, 'work_date' => '2026-09-08', 'generation_kind' => 'calculated']], $impact->json('impact'));
        $this->assertSame(0, ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->whereNotNull('effective_from')->count());

        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $late->id, 'effective_from' => '2026-09-01', 'confirm_impact' => true])
            ->assertCreated()
            ->assertJsonPath('impact.0.work_date', '2026-09-08');
        $stored = AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->get();
        $this->assertCount(1, $stored);
        $this->assertSame($this->versionOf($general), $stored->first()->shift_version_id);

        $assignment = ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->whereNotNull('effective_from')->sole();
        $this->postJson('/api/roster/assignments/'.$assignment->id.'/end', ['effective_to' => '2026-09-05'])->assertStatus(409);
        $this->postJson('/api/roster/assignments/'.$assignment->id.'/end', ['effective_to' => '2026-09-05', 'confirm_impact' => true])->assertOk()->assertJsonPath('assignment.effective_to', '2026-09-05');
        $this->postJson('/api/roster/assignments/'.$assignment->id.'/end', ['effective_to' => '2026-09-10'])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_SHIFT_ASSIGNMENT_ENDED)->count());
    }

    public function test_roster_routes_need_the_roster_grant_and_stay_inside_the_active_company(): void
    {
        $own = $this->company('Synthetic Roster Own');
        $other = $this->company('Synthetic Roster Other');
        $foreignEmployee = $this->employee($other, 'RO-X');
        $foreignShift = $this->shift($other, 'Foreign', '09:00', '18:00', false);

        $clerk = $this->signInFor($own, false);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $clerk->id, 'company_id' => $own->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $this->getJson('/api/roster/options')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_ROSTER);
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$foreignEmployee->id], 'shift_id' => $foreignShift->id, 'effective_from' => '2026-09-01'])->assertForbidden();

        $this->manager($own);
        $ownEmployee = $this->employee($own, 'RO-1');
        $ownShift = $this->shift($own, 'Own', '09:00', '18:00', false);
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$foreignEmployee->id], 'shift_id' => $ownShift->id, 'effective_from' => '2026-09-01'])->assertUnprocessable()->assertJsonValidationErrors(['employee_ids']);
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$ownEmployee->id], 'shift_id' => $foreignShift->id, 'effective_from' => '2026-09-01'])->assertUnprocessable()->assertJsonValidationErrors(['shift_id']);
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$ownEmployee->id], 'shift_id' => $ownShift->id, 'effective_from' => '2026-09-01', 'company_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->assertSame(['Own'], collect($this->getJson('/api/roster/options')->assertOk()->json('shifts'))->pluck('name')->all());

        auth()->logout();
        $this->getJson('/api/roster/options')->assertUnauthorized();
        $this->assertSame(0, ShiftAssignmentCandidate::query()->whereIn('company_id', [$own->id, $other->id])->count());
    }

    public function test_departments_and_member_links_are_audited_company_scoped_and_need_employee_management(): void
    {
        $company = $this->company('Synthetic Roster Links');
        $other = $this->company('Synthetic Roster Links Other');
        $employee = $this->employee($company, 'RL-1');
        $second = $this->employee($company, 'RL-2');
        $foreign = $this->employee($other, 'RL-X');
        $department = Department::query()->create(['company_id' => $company->id, 'name' => 'Synthetic Floor', 'status' => 'Active']);
        $foreignDepartment = Department::query()->create(['company_id' => $other->id, 'name' => 'Synthetic Elsewhere', 'status' => 'Active']);

        $this->signInFor($company, false);
        $this->putJson('/api/employees/'.$employee->id.'/department', ['department_id' => $department->id])->assertForbidden();

        $manager = $this->signInFor($company, true);
        $this->putJson('/api/employees/'.$employee->id.'/department', ['department_id' => $department->id])->assertOk()->assertJsonPath('department_id', $department->id);
        $this->putJson('/api/employees/'.$employee->id.'/department', ['department_id' => $foreignDepartment->id])->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
        $this->putJson('/api/employees/'.$foreign->id.'/department', ['department_id' => $department->id])->assertNotFound();
        $this->assertSame($department->id, $employee->fresh()->department_id);

        $membership = CompanyMembership::query()->where('user_id', $manager->id)->where('company_id', $company->id)->sole();
        $this->putJson('/api/company/members/'.$membership->id.'/employee', ['employee_id' => $employee->id])->assertOk()->assertJsonPath('employee_id', $employee->id);
        $peer = CompanyMembership::query()->create(['user_id' => User::query()->create(['name' => 'Synthetic Peer', 'email' => 'peer-'.uniqid().'@example.test', 'password' => 'synthetic-passphrase-1'])->id, 'company_id' => $company->id, 'status' => 'active']);
        $this->putJson('/api/company/members/'.$peer->id.'/employee', ['employee_id' => $employee->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->putJson('/api/company/members/'.$peer->id.'/employee', ['employee_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->putJson('/api/company/members/'.$peer->id.'/employee', ['employee_id' => $second->id])->assertOk();

        $actions = AuditEvent::query()->where('company_id', $company->id)->pluck('action_kind')->countBy()->all();
        $this->assertSame(1, $actions[AuditEvent::ACTION_DEPARTMENT_ASSIGNED] ?? 0);
        $this->assertSame(2, $actions[AuditEvent::ACTION_MEMBER_EMPLOYEE_LINKED] ?? 0);
    }

    public function test_the_schedule_rule_supports_hybrid_and_needs_confirmation_when_calculated_days_exist(): void
    {
        $company = $this->company('Synthetic Roster Rule');
        $user = $this->manager($company);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, 'authorized_at' => now()]);
        $employee = $this->employee($company, 'RR-1');
        $this->policy($company);
        $general = $this->shift($company, 'General', '09:00', '18:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);

        $this->putJson('/api/attendance/setup/schedule-rule', ['shift_winner' => 'hybrid', 'employee_future_roster_visible' => true])
            ->assertOk()
            ->assertJsonPath('policy.shift_winner', 'hybrid')
            ->assertJsonPath('policy.employee_future_roster_visible', true);
        $this->putJson('/api/attendance/setup/schedule-rule', ['shift_winner' => 'weekly', 'employee_future_roster_visible' => true])->assertUnprocessable()->assertJsonValidationErrors(['shift_winner']);

        $this->punch($company, $employee, '2026-09-08T09:00:00+06:00');
        $this->calculate($employee, '2026-09-08');
        $this->putJson('/api/attendance/setup/schedule-rule', ['shift_winner' => 'roster', 'employee_future_roster_visible' => true])->assertStatus(409)->assertJsonPath('impact.0.work_date', '2026-09-08');
        $this->assertSame('hybrid', AttendancePolicy::query()->where('company_id', $company->id)->value('shift_winner'));
        $this->putJson('/api/attendance/setup/schedule-rule', ['shift_winner' => 'roster', 'employee_future_roster_visible' => false, 'confirm_impact' => true])->assertOk()->assertJsonPath('policy.shift_winner', 'roster');
        $this->assertSame(2, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_SCHEDULE_RULE_UPDATED)->count());
    }

    public function test_schedule_writes_hold_the_period_lock_inside_their_transaction_and_refuse_finalized_dates(): void
    {
        $company = $this->company('Synthetic Schedule Lock');
        $this->manager($company);
        $employee = $this->employee($company, 'SL-1');
        $this->policy($company);
        $general = $this->shift($company, 'General', '09:00', '18:00', false);
        $key = AttendanceLocks::periodKey($company->id);

        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('pgsql_lock_probe');
        try {
            $this->assertSame('proedge_new_hrms_test', $probe->selectOne('select current_database() as name')->name);
            $this->assertNotSame(DB::selectOne('select pg_backend_pid() as pid')->pid, $probe->selectOne('select pg_backend_pid() as pid')->pid);
            $this->assertTrue($this->probeTry($probe, 'pg_try_advisory_xact_lock', $key), 'Nothing may hold the period lock before the schedule write.');

            $assign = $this->recordWrite($probe, $key, fn () => $this->postJson('/api/roster/assignments', [
                'employee_ids' => [$employee->id], 'shift_id' => $general->id, 'effective_from' => '2026-09-01', 'effective_to' => '2026-09-30',
            ])->assertCreated());
            $this->assertFalse($assign['probe']['exclusive'], 'Finalization must wait while the assignment transaction is open.');
            $this->assertTrue($assign['probe']['shared'], 'Other writers must not be blocked.');
            $this->assertLockedBeforeWrite($assign, 'insert into "shift_assignment_candidates"');

            // The assignment above now holds the key for the rest of this test transaction, so the
            // draft save is attributed by its own SQL order rather than by the probe.
            $draft = $this->recordWrite($probe, $key, fn () => $this->postJson('/api/roster/entries', ['entries' => [
                ['employee_id' => $employee->id, 'work_date' => '2026-10-05', 'kind' => 'off'],
            ]])->assertCreated());
            $this->assertLockedBeforeWrite($draft, 'insert into "shift_assignment_candidates"');

            AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'period_state' => 'finalized']);
            $rows = ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->count();
            $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $general->id, 'effective_from' => '2026-11-10'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['effective_from']);
            $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => '2026-11-12', 'kind' => 'off']]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['entries']);
            $this->assertSame($rows, ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->count());
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    private function probeTry(\Illuminate\Database\Connection $probe, string $function, string $key): bool
    {
        return (bool) $probe->selectOne('select '.$function.'(hashtext(?)::bigint) as acquired', [$key])->acquired;
    }

    /**
     * Records the write's SQL in order and, when its in-transaction finalized-period check
     * runs, probes the lock from the independent session.
     *
     * @return array{key: string, queries: list<array{sql: string, bindings: array<int, mixed>, level: int}>, probe: array{exclusive: ?bool, shared: ?bool}}
     */
    private function recordWrite(\Illuminate\Database\Connection $probe, string $key, callable $write): array
    {
        $seen = ['key' => $key, 'queries' => [], 'probe' => ['exclusive' => null, 'shared' => null]];
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$seen, &$armed, $probe, $key): void {
            if (! $armed || $query->connectionName === 'pgsql_lock_probe') {
                return;
            }
            $level = $query->connection->transactionLevel();
            $seen['queries'][] = ['sql' => $query->sql, 'bindings' => $query->bindings, 'level' => $level];
            if ($seen['probe']['exclusive'] === null && $level > 1 && str_contains($query->sql, '"attendance_periods"') && in_array('finalized', $query->bindings, true)) {
                $seen['probe'] = [
                    'exclusive' => $this->probeTry($probe, 'pg_try_advisory_xact_lock', $key),
                    'shared' => $this->probeTry($probe, 'pg_try_advisory_xact_lock_shared', $key),
                ];
            }
        });
        try {
            $write();
        } finally {
            $armed = false;
        }

        return $seen;
    }

    /**
     * Inside the write transaction (deeper than the test's own transaction), the shared period
     * lock is issued before the finalized-period check, and the check precedes the insert.
     *
     * @param  array{key: string, queries: list<array{sql: string, bindings: array<int, mixed>, level: int}>, probe: array<string, ?bool>}  $seen
     */
    private function assertLockedBeforeWrite(array $seen, string $insert): void
    {
        $lock = $check = $write = null;
        foreach ($seen['queries'] as $index => $query) {
            if ($query['level'] < 2) {
                continue;
            }
            if ($lock === null && str_contains($query['sql'], 'pg_advisory_xact_lock_shared') && ($query['bindings'][0] ?? null) === $seen['key']) {
                $lock = $index;
            } elseif ($lock !== null && $check === null && str_contains($query['sql'], '"attendance_periods"') && in_array('finalized', $query['bindings'], true)) {
                $check = $index;
            } elseif ($check !== null && $write === null && str_starts_with($query['sql'], $insert)) {
                $write = $index;
            }
        }
        $this->assertNotNull($lock, 'The shared period lock must be taken inside the write transaction.');
        $this->assertNotNull($check, 'The finalized-period check must run after the lock, inside the write transaction.');
        $this->assertNotNull($write, 'The write must follow the check: '.$insert);
    }

    private function manager(Company $company): User
    {
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ROSTER, 'authorized_at' => now()]);

        return $user;
    }

    private function policy(Company $company): void
    {
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => 'default',
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);
    }

    private function shift(Company $company, string $name, string $start, string $end, bool $crosses): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function versionOf(Shift $shift): string
    {
        return ShiftVersion::query()->where('shift_id', $shift->id)->value('id');
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic roster test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('versions'))->last();
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }
}
