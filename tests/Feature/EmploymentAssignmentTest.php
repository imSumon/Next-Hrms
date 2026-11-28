<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\LocationNode;
use App\Models\RosterMonth;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M3: effective-dated employment facts over [effective_from, effective_to).
 * Companies here have no attendance policy, so "today" is the application time zone.
 */
class EmploymentAssignmentTest extends EmployeeDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.employment_assignments.enabled' => true]);
    }

    public function test_the_flag_hides_the_endpoints_and_employee_management_is_required(): void
    {
        $s = $this->scenario();
        config(['attendance.employment_assignments.enabled' => false]);
        $this->getJson($this->url($s['employee']))->assertNotFound();
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id]))->assertNotFound();
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());

        config(['attendance.employment_assignments.enabled' => true]);
        $this->signInFor($s['company'], false, 'active', true);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id]))
            ->assertForbidden()
            ->assertJsonPath('message', 'Employee changes are not authorized.');

        // Source, actor, episode and closing fields are never accepted from the payload.
        $this->signInFor($s['company'], true, 'active', true);
        foreach (['source' => 'migration', 'created_by_user_id' => $s['user']->id, 'effective_to' => $this->day(1), 'employment_episode_id' => $s['episode']->id] as $field => $value) {
            $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id, $field => $value]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
    }

    public function test_a_first_fact_and_a_backdated_change_close_the_interval_and_keep_the_department_mirror(): void
    {
        $s = $this->scenario();
        $start = $this->day(-30);
        $first = $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id, 'designation_id' => $s['operator']->id], $start))
            ->assertCreated()
            ->assertJsonPath('department_id', $s['floor']->id)
            ->assertJsonCount(2, 'started')
            ->assertJsonCount(0, 'ended');
        $this->assertSame($s['floor']->id, $s['employee']->fresh()->department_id);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $s['employee']->id)->where('action_kind', AuditEvent::ACTION_DEPARTMENT_ASSIGNED)->count());

        $change = $this->day(-10);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['finishing']->id], $change))
            ->assertCreated()
            ->assertJsonPath('ended.0.effective_from', $start)
            ->assertJsonPath('ended.0.effective_to', $change)
            ->assertJsonPath('started.0.effective_from', $change)
            ->assertJsonPath('started.0.effective_to', null);
        $this->assertSame($s['finishing']->id, $s['employee']->fresh()->department_id);

        $departments = EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->where('fact_kind', 'department')->orderBy('effective_from')->get();
        $this->assertCount(2, $departments);
        $this->assertSame($change, $departments[0]->effective_to->toDateString());
        $this->assertSame($s['user']->id, $departments[0]->closed_by_user_id);
        $this->assertNull($departments[1]->effective_to);
        $this->assertSame('manual', $departments[1]->source);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $s['employee']->id)->where('action_kind', AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_ENDED)->count());
        $this->assertSame(3, AuditEvent::query()->where('subject_id', $s['employee']->id)->where('action_kind', AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_STARTED)->count());

        // Same value, a date not after the current start, and a future date are refused.
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['finishing']->id], $this->day(-5)))
            ->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id], $change))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id], $this->day(1)))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        $this->getJson($this->url($s['employee']))->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_episode_integrity_never_invents_employment_dates(): void
    {
        $s = $this->scenario();
        $noEpisode = Employee::query()->create(['company_id' => $s['company']->id, 'employee_code' => 'EA-NONE', 'display_name' => 'No Episode']);
        $this->postJson($this->url($noEpisode), $this->body(['department_id' => $s['floor']->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(['employment_episode_id']);

        $separated = Employee::query()->create(['company_id' => $s['company']->id, 'employee_code' => 'EA-SEP', 'display_name' => 'Separated']);
        EmploymentEpisode::query()->create(['company_id' => $s['company']->id, 'employee_id' => $separated->id, 'joining_date' => $this->day(-90), 'last_working_date' => $this->day(-20), 'episode_status' => 'separated']);
        $this->postJson($this->url($separated), $this->body(['department_id' => $s['floor']->id], $this->day(-30)))
            ->assertUnprocessable()->assertJsonValidationErrors(['employment_episode_id']);

        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id], $this->day(-61)))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        // A fact still open on a previous employment blocks the new employment's facts.
        $rejoiner = Employee::query()->create(['company_id' => $s['company']->id, 'employee_code' => 'EA-REJ', 'display_name' => 'Rejoiner']);
        $old = EmploymentEpisode::query()->create(['company_id' => $s['company']->id, 'employee_id' => $rejoiner->id, 'joining_date' => $this->day(-200), 'last_working_date' => $this->day(-100), 'episode_status' => 'separated']);
        EmploymentEpisode::query()->create(['company_id' => $s['company']->id, 'employee_id' => $rejoiner->id, 'joining_date' => $this->day(-50), 'last_working_date' => null, 'episode_status' => 'Open']);
        $this->insertFact($s, ['employee_id' => $rejoiner->id, 'employment_episode_id' => $old->id, 'fact_kind' => 'designation', 'designation_id' => $s['operator']->id, 'effective_from' => $this->day(-200)]);
        $this->postJson($this->url($rejoiner), $this->body(['department_id' => $s['floor']->id], $this->day(-40)))
            ->assertUnprocessable()->assertJsonValidationErrors(['employment_episode_id']);

        // The database refuses an episode that belongs to another employee.
        $this->assertSame('23503', $this->sqlState(fn () => $this->insertFact($s, ['employment_episode_id' => $old->id, 'fact_kind' => 'department', 'department_id' => $s['floor']->id, 'effective_from' => $this->day(-30)])));
    }

    public function test_company_isolation_for_employees_masters_and_database_references(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('South');
        $this->signInFor($s['company'], true, 'active', true);

        $this->getJson($this->url($other['employee']))->assertNotFound();
        $this->postJson($this->url($other['employee']), $this->body(['department_id' => $s['floor']->id]))->assertNotFound();
        foreach (['department_id' => $other['floor']->id, 'designation_id' => $other['operator']->id, 'branch_id' => $other['gazipur']->id] as $field => $foreign) {
            $this->postJson($this->url($s['employee']), $this->body([$field => $foreign]))
                ->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());

        $this->assertSame('23503', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'department', 'department_id' => $other['floor']->id, 'effective_from' => $this->day(-5)])));
        $this->assertSame('23503', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'location', 'branch_id' => $s['gazipur']->id, 'location_node_id' => $s['woven']->id, 'effective_from' => $this->day(-5)])));
        $this->assertSame('23514', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'department', 'department_id' => $s['floor']->id, 'branch_id' => $s['gazipur']->id, 'effective_from' => $this->day(-5)])));
    }

    public function test_the_database_rejects_overlap_and_protects_closed_history(): void
    {
        $s = $this->scenario();
        $id = $this->insertFact($s, ['fact_kind' => 'department', 'department_id' => $s['floor']->id, 'effective_from' => $this->day(-30)]);

        $this->assertSame('23P01', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'department', 'department_id' => $s['finishing']->id, 'effective_from' => $this->day(-10)])));
        $this->assertSame('P0001', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'designation', 'designation_id' => $s['operator']->id, 'effective_from' => $this->day(-30), 'effective_to' => $this->day(-20), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id])));
        // A different kind may overlap.
        $this->insertFact($s, ['fact_kind' => 'designation', 'designation_id' => $s['operator']->id, 'effective_from' => $this->day(-30)]);

        $table = DB::table('employment_assignments')->where('id', $id);
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->update(['effective_to' => $this->day(-10)])));
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->update(['effective_to' => $this->day(-10), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id, 'reason' => 'Rewritten'])));
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->update(['department_id' => $s['finishing']->id])));
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->delete()));
        $this->assertSame('P0001', $this->sqlState(fn () => DB::statement('TRUNCATE employment_assignments')));

        (clone $table)->update(['effective_to' => $this->day(-10), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id]);
        $this->assertSame($this->day(-10), EmploymentAssignment::query()->find($id)->effective_to->toDateString());
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->update(['effective_to' => $this->day(-5), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id])));
        $this->assertSame('P0001', $this->sqlState(fn () => (clone $table)->delete()));
        $this->assertSame('23514', $this->sqlState(fn () => $this->insertFact($s, ['fact_kind' => 'branch', 'branch_id' => $s['gazipur']->id, 'effective_from' => $this->day(-10), 'effective_to' => $this->day(-10), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id, 'source' => 'migration'])));

        // Half-open: [D, D+1) is one valid day and the next interval may start at D+1.
        $this->insertFact($s, ['fact_kind' => 'branch', 'branch_id' => $s['gazipur']->id, 'effective_from' => $this->day(-12), 'effective_to' => $this->day(-11), 'closed_at' => now(), 'closed_by_user_id' => $s['user']->id, 'source' => 'migration']);
        $this->insertFact($s, ['fact_kind' => 'branch', 'branch_id' => $s['ashulia']->id, 'effective_from' => $this->day(-11)]);
        $this->assertSame(2, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->where('fact_kind', 'branch')->count());
    }

    public function test_history_gaps_are_never_back_filled_by_an_ordinary_change(): void
    {
        $s = $this->scenario();
        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => $s['gazipur']->id, 'location_node_id' => $s['knit']->id], $this->day(-40)))->assertCreated();
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => null], $this->day(-20)))
            ->assertCreated()->assertJsonCount(0, 'started')->assertJsonPath('ended.0.effective_to', $this->day(-20));
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => null], $this->day(-10)))
            ->assertUnprocessable()->assertJsonValidationErrors(['location_node_id']);
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => $s['knit']->id], $this->day(-25)))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => $s['knit']->id], $this->day(-15)))->assertCreated();
        // Department, designation and branch cannot be ended without a replacement.
        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => null], $this->day(-5)))
            ->assertUnprocessable()->assertJsonValidationErrors(['branch_id']);
    }

    public function test_branch_and_location_stay_consistent_over_the_whole_interval(): void
    {
        $s = $this->scenario();
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => $s['knit']->id], $this->day(-30)))
            ->assertUnprocessable()->assertJsonPath('errors.location_node_id.0', 'Record the branch before the location.');
        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => $s['gazipur']->id, 'location_node_id' => $s['woven']->id], $this->day(-30)))
            ->assertUnprocessable()->assertJsonPath('errors.location_node_id.0', 'Choose a location that belongs to the branch.');
        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => $s['gazipur']->id], $this->day(-30)))->assertCreated();
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => $s['knit']->id], $this->day(-35)))
            ->assertUnprocessable()->assertJsonValidationErrors(['location_node_id']);
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => $s['knit']->id], $this->day(-25)))->assertCreated();

        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => $s['ashulia']->id], $this->day(-10)))
            ->assertUnprocessable()->assertJsonPath('errors.location_node_id.0', 'Choose a location in the new branch or end the current location.');
        $this->postJson($this->url($s['employee']), $this->body(['branch_id' => $s['ashulia']->id, 'location_node_id' => $s['woven']->id], $this->day(-10)))
            ->assertCreated()->assertJsonCount(2, 'started')->assertJsonCount(2, 'ended');

        $location = EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->where('fact_kind', 'location')->whereNull('effective_to')->sole();
        $this->assertSame($s['ashulia']->id, $location->branch_id);
        $this->assertSame($this->day(-10), $location->effective_from->toDateString());
    }

    public function test_locked_roster_months_and_finalized_periods_refuse_the_whole_affected_range(): void
    {
        $s = $this->scenario();
        AttendancePeriod::query()->create(['company_id' => $s['company']->id, 'period_start' => $this->day(-50), 'period_end' => $this->day(-41), 'period_state' => 'finalized', 'finalized_by_user_id' => $s['user']->id, 'finalized_at' => now()]);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id], $this->day(-45)))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id], $this->day(-30)))->assertCreated();

        // A month locked after the effective date (even a future one) is part of the affected range.
        $next = Carbon::now('UTC')->addMonthNoOverflow()->startOfMonth()->toDateString();
        $month = RosterMonth::query()->create(['company_id' => $s['company']->id, 'roster_month' => $next, 'lock_state' => 'locked', 'locked_by_user_id' => $s['user']->id, 'locked_at' => now()]);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['finishing']->id], $this->day(0)))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertSame($s['floor']->id, $s['employee']->fresh()->department_id);

        $month->update(['lock_state' => 'open']);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['finishing']->id], $this->day(0)))->assertCreated();
    }

    public function test_masters_with_current_facts_cannot_be_withdrawn_but_ended_or_foreign_facts_do_not_block(): void
    {
        $s = $this->scenario();
        $other = $this->scenario('South');
        $this->signInFor($other['company'], true, 'active', true);
        $this->postJson($this->url($other['employee']), $this->body(['department_id' => $other['floor']->id]))->assertCreated();

        $this->signInFor($s['company'], true, 'active', true);
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id, 'designation_id' => $s['operator']->id, 'branch_id' => $s['gazipur']->id, 'location_node_id' => $s['knit']->id], $this->day(-30)))->assertCreated();

        $this->putJson('/api/departments/'.$s['floor']->id, ['name' => $s['floor']->name, 'status' => 'withdrawn'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'Employees are currently assigned to this department. Change their assignments first.');
        $this->putJson('/api/designations/'.$s['operator']->id, ['name' => $s['operator']->name, 'status' => 'withdrawn'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->putJson('/api/location-nodes/'.$s['knit']->id, ['name' => $s['knit']->name, 'status' => 'withdrawn'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'Employees are currently assigned to this unit. Change their assignments first.');
        $this->assertSame('Active', $s['floor']->fresh()->status);

        // Renames still work; a master without current facts can still be withdrawn.
        $this->putJson('/api/departments/'.$s['floor']->id, ['name' => 'Sewing Floor', 'status' => 'Active'])->assertOk();
        $this->putJson('/api/departments/'.$s['finishing']->id, ['name' => $s['finishing']->name, 'status' => 'withdrawn'])->assertOk();

        // Once the location fact has ended, the unit can be withdrawn; the branch is still referenced by its branch fact.
        $this->postJson($this->url($s['employee']), $this->body(['location_node_id' => null], $this->day(-10)))->assertCreated();
        $this->putJson('/api/location-nodes/'.$s['knit']->id, ['name' => $s['knit']->name, 'status' => 'withdrawn'])->assertOk();
        $this->putJson('/api/location-nodes/'.$s['woven']->id, ['name' => $s['woven']->name, 'status' => 'withdrawn'])->assertOk();
        $this->putJson('/api/branches/'.$s['gazipur']->id, ['name' => $s['gazipur']->name, 'status' => 'withdrawn'])
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'Employees are currently assigned to this branch. Change their assignments first.');
        $this->putJson('/api/branches/'.$s['ashulia']->id, ['name' => $s['ashulia']->name, 'status' => 'withdrawn'])->assertOk();
    }

    public function test_an_audit_failure_rolls_back_every_assignment_write(): void
    {
        $s = $this->scenario();
        $this->mock(EmployeeAuditTrail::class, function ($mock): void {
            $mock->shouldReceive('record')->andThrow(new \RuntimeException('audit failed'));
        });
        $this->postJson($this->url($s['employee']), $this->body(['department_id' => $s['floor']->id, 'branch_id' => $s['gazipur']->id]))->assertStatus(500);
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
        $this->assertNull($s['employee']->fresh()->department_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $label = 'North'): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Garments '.$label, 'status' => 'Active']);
        $user = $this->signInFor($company, true, 'active', true);
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'EA-'.$label, 'display_name' => 'Operator '.$label]);
        $episode = EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $this->day(-60), 'last_working_date' => null, 'episode_status' => 'Open']);
        $gazipur = Branch::query()->create(['company_id' => $company->id, 'name' => 'Gazipur Site', 'status' => 'Active']);
        $ashulia = Branch::query()->create(['company_id' => $company->id, 'name' => 'Ashulia Site', 'status' => 'Active']);

        return [
            'company' => $company,
            'user' => $user,
            'employee' => $employee,
            'episode' => $episode,
            'floor' => Department::query()->create(['company_id' => $company->id, 'name' => 'Sewing', 'status' => 'Active']),
            'finishing' => Department::query()->create(['company_id' => $company->id, 'name' => 'Finishing', 'status' => 'Active']),
            'operator' => Designation::query()->create(['company_id' => $company->id, 'name' => 'Sewing Operator', 'status' => 'Active']),
            'gazipur' => $gazipur,
            'ashulia' => $ashulia,
            'knit' => LocationNode::query()->create(['company_id' => $company->id, 'branch_id' => $gazipur->id, 'name' => 'Knit-1', 'status' => 'Active']),
            'woven' => LocationNode::query()->create(['company_id' => $company->id, 'branch_id' => $ashulia->id, 'name' => 'Woven-1', 'status' => 'Active']),
        ];
    }

    private function url(Employee $employee): string
    {
        return '/api/employees/'.$employee->id.'/employment-assignments';
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function body(array $changes, ?string $from = null): array
    {
        return ['effective_from' => $from ?? $this->day(-30), 'reason' => 'Synthetic placement'] + $changes;
    }

    private function day(int $offset): string
    {
        return Carbon::now('UTC')->startOfDay()->addDays($offset)->toDateString();
    }

    /**
     * Direct insert, bypassing the registry, to exercise database constraints.
     *
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $values
     */
    private function insertFact(array $s, array $values): string
    {
        $id = strtoupper((string) Str::ulid());
        DB::table('employment_assignments')->insert($values + [
            'id' => $id,
            'company_id' => $s['company']->id,
            'employee_id' => $s['employee']->id,
            'employment_episode_id' => $s['episode']->id,
            'source' => 'manual',
            'reason' => 'Direct database check',
            'created_by_user_id' => $s['user']->id,
            'created_at' => now(),
        ]);

        return $id;
    }

    /**
     * Runs $work inside a savepoint and returns the SQLSTATE it failed with, or null.
     */
    private function sqlState(callable $work): ?string
    {
        try {
            DB::transaction(fn () => $work());
        } catch (QueryException $exception) {
            return (string) ($exception->errorInfo[0] ?? $exception->getCode());
        }

        return null;
    }
}
