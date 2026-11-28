<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Employees\EmploymentEpisodeRegistry;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\RosterMonth;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-A: employment episodes and the legacy department endpoint
 * working with effective-dated employment assignments. Every guard is
 * data-driven: employees without assignment facts behave as before.
 */
class EmploymentLifecycleAssignmentTest extends EmployeeDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['attendance.employment_assignments.enabled' => true]);
    }

    public function test_employees_without_facts_keep_the_previous_episode_behaviour(): void
    {
        $s = $this->scenario();
        // No last working date is needed and dates may move freely when no facts exist.
        $this->episodes()->update($s['episode'], ['joining_date' => $this->day(-70), 'episode_status' => 'Open', 'last_working_date' => null]);
        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-70), 'episode_status' => 'separated', 'last_working_date' => null]);
        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-65), 'episode_status' => 'separated', 'last_working_date' => $this->day(-3)]);
        $this->episodes()->create($s['employee'], ['joining_date' => $this->day(-20), 'episode_status' => 'Open', 'last_working_date' => null]);
        $this->assertSame(2, EmploymentEpisode::query()->where('employee_id', $s['employee']->id)->count());
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
    }

    public function test_separation_closes_every_open_fact_at_the_day_after_the_last_working_date(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $this->recordFacts($s, ['department_id' => $s['finishing']->id], $this->day(-20));
        $this->recordFacts($s, ['branch_id' => $s['branch']->id], $this->day(-20));

        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => $this->day(-5)]);

        $this->assertSame('separated', $s['episode']->fresh()->episode_status);
        $this->assertSame(0, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->whereNull('effective_to')->count());
        $closedNow = EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->whereDate('effective_to', $this->day(-4))->get();
        $this->assertCount(2, $closedNow);
        // The earlier department interval keeps its original end.
        $this->assertSame(1, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->whereDate('effective_to', $this->day(-20))->count());
        $endedBySeparation = AuditEvent::query()
            ->where('subject_id', $s['employee']->id)
            ->where('action_kind', AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_ENDED)
            ->get()
            ->filter(fn (AuditEvent $event): bool => ($event->new_value['ended_by_episode'] ?? null) === $s['episode']->id);
        $this->assertCount(2, $endedBySeparation);
    }

    public function test_ending_an_employment_with_facts_needs_a_last_working_date_that_does_not_cut_history(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $this->recordFacts($s, ['department_id' => $s['finishing']->id], $this->day(-10));

        $this->assertSame(['last_working_date'], array_keys($this->refused(fn () => $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => null]))));
        // The current department started on day -10; a last working date of day -12 would end employment before it.
        $this->assertSame(['last_working_date'], array_keys($this->refused(fn () => $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'inactive', 'last_working_date' => $this->day(-12)]))));
        $this->assertSame('Open', $s['episode']->fresh()->episode_status);
        $this->assertSame(1, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->whereNull('effective_to')->count());
    }

    public function test_separation_respects_locked_roster_months_and_finalized_periods_from_the_closing_date(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $last = $this->day(-5);
        $closing = $this->day(-4);
        $separate = fn () => $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => $last]);

        $month = RosterMonth::query()->create(['company_id' => $s['company']->id, 'roster_month' => Carbon::parse($closing)->startOfMonth()->toDateString(), 'lock_state' => 'locked', 'locked_by_user_id' => $s['user']->id, 'locked_at' => now()]);
        $this->assertSame(['last_working_date'], array_keys($this->refused($separate)));
        $month->update(['lock_state' => 'open']);

        $period = AttendancePeriod::query()->create(['company_id' => $s['company']->id, 'period_start' => $this->day(-10), 'period_end' => $this->day(-3), 'period_state' => 'finalized', 'finalized_by_user_id' => $s['user']->id, 'finalized_at' => now()]);
        $this->assertSame(['last_working_date'], array_keys($this->refused($separate)));
        $this->assertSame('Open', $s['episode']->fresh()->episode_status);
        $period->update(['period_state' => 'open']);

        // A month locked before the closing date is not affected.
        RosterMonth::query()->create(['company_id' => $s['company']->id, 'roster_month' => Carbon::parse($closing)->subMonthsNoOverflow(2)->startOfMonth()->toDateString(), 'lock_state' => 'locked', 'locked_by_user_id' => $s['user']->id, 'locked_at' => now()]);
        $separate();
        $this->assertSame($closing, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->sole()->effective_to->toDateString());
    }

    public function test_an_audit_failure_during_separation_rolls_back_the_episode_and_the_facts(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $this->mock(EmployeeAuditTrail::class, function ($mock): void {
            $mock->shouldReceive('record')->andThrow(new \RuntimeException('audit failed'));
        });
        try {
            $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => $this->day(-5)]);
            $this->fail('The audit failure should have been raised.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit failed', $exception->getMessage());
        }
        $this->assertSame('Open', $s['episode']->fresh()->episode_status);
        $this->assertNull(EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->sole()->effective_to);
    }

    public function test_rejoining_keeps_previous_history_and_never_overlaps_it(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));

        // A closed historical episode cannot be added over dates that have facts.
        $this->assertSame(['joining_date'], array_keys($this->refused(fn () => $this->episodes()->create($s['employee'], ['joining_date' => $this->day(-100), 'episode_status' => 'separated', 'last_working_date' => $this->day(-50)]))));

        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => $this->day(-20)]);
        $this->assertSame(['joining_date'], array_keys($this->refused(fn () => $this->episodes()->create($s['employee'], ['joining_date' => $this->day(-25), 'episode_status' => 'Open', 'last_working_date' => null]))));

        $rejoined = $this->episodes()->create($s['employee'], ['joining_date' => $this->day(-10), 'episode_status' => 'Open', 'last_working_date' => null]);
        $this->recordFacts($s, ['department_id' => $s['finishing']->id], $this->day(-10));
        $facts = EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->orderBy('effective_from')->get();
        $this->assertCount(2, $facts);
        $this->assertSame($s['episode']->id, $facts[0]->employment_episode_id);
        $this->assertSame($this->day(-19), $facts[0]->effective_to->toDateString());
        $this->assertSame($rejoined->id, $facts[1]->employment_episode_id);
    }

    public function test_episode_date_edits_cannot_contradict_recorded_history(): void
    {
        $s = $this->scenario();
        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $this->assertSame(['joining_date'], array_keys($this->refused(fn () => $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-30), 'episode_status' => 'Open', 'last_working_date' => null]))));
        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-80), 'episode_status' => 'Open', 'last_working_date' => null]);

        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-80), 'episode_status' => 'separated', 'last_working_date' => $this->day(-5)]);
        $this->assertSame(['last_working_date'], array_keys($this->refused(fn () => $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-80), 'episode_status' => 'separated', 'last_working_date' => $this->day(-7)]))));
        // A status change between closed states keeps the date and is allowed.
        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-80), 'episode_status' => 'inactive', 'last_working_date' => $this->day(-5)]);
        $this->assertSame('inactive', $s['episode']->fresh()->episode_status);
    }

    public function test_the_legacy_department_endpoint_is_unchanged_while_the_flag_is_off(): void
    {
        $s = $this->scenario();
        config(['attendance.employment_assignments.enabled' => false]);
        $this->putJson('/api/employees/'.$s['employee']->id.'/department', ['department_id' => $s['sewing']->id])
            ->assertOk()->assertJsonPath('department_id', $s['sewing']->id);
        $this->putJson('/api/employees/'.$s['employee']->id.'/department', ['department_id' => null])
            ->assertOk()->assertJsonPath('department_id', null);
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
        $this->assertSame(2, AuditEvent::query()->where('subject_id', $s['employee']->id)->where('action_kind', AuditEvent::ACTION_DEPARTMENT_ASSIGNED)->count());
    }

    public function test_with_the_flag_on_the_legacy_endpoint_records_a_department_fact_for_an_open_employment(): void
    {
        $s = $this->scenario();
        $url = '/api/employees/'.$s['employee']->id.'/department';
        $this->putJson($url, ['department_id' => $s['sewing']->id])->assertOk()->assertJsonPath('department_id', $s['sewing']->id);
        $fact = EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->sole();
        $this->assertSame('legacy_department', $fact->source);
        $this->assertSame($this->day(0), $fact->effective_from->toDateString());
        $this->assertSame($s['sewing']->id, $s['employee']->fresh()->department_id);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $s['employee']->id)->where('action_kind', AuditEvent::ACTION_DEPARTMENT_ASSIGNED)->count());

        // Unchanged department: a no-op, as before.
        $this->putJson($url, ['department_id' => $s['sewing']->id])->assertOk();
        $this->assertSame(1, EmploymentAssignment::query()->where('employee_id', $s['employee']->id)->count());
        $this->putJson($url, ['department_id' => null])->assertUnprocessable()->assertJsonValidationErrors(['department_id']);

        $foreign = $this->scenario('South');
        $this->signInFor($s['company'], true, 'active', true);
        $this->putJson($url, ['department_id' => $foreign['sewing']->id])->assertUnprocessable()->assertJsonValidationErrors(['department_id']);
        $this->putJson('/api/employees/'.$foreign['employee']->id.'/department', ['department_id' => $s['sewing']->id])->assertNotFound();
    }

    public function test_with_the_flag_on_employees_without_employment_use_the_legacy_path_and_ended_employment_is_refused(): void
    {
        $s = $this->scenario();
        $noEpisode = Employee::query()->create(['company_id' => $s['company']->id, 'employee_code' => 'LC-NONE', 'display_name' => 'No Episode']);
        $this->putJson('/api/employees/'.$noEpisode->id.'/department', ['department_id' => $s['sewing']->id])->assertOk();
        $this->assertSame($s['sewing']->id, $noEpisode->fresh()->department_id);
        $this->assertSame(0, EmploymentAssignment::query()->where('employee_id', $noEpisode->id)->count());

        $this->recordFacts($s, ['department_id' => $s['sewing']->id], $this->day(-40));
        $this->episodes()->update($s['episode']->fresh(), ['joining_date' => $this->day(-60), 'episode_status' => 'separated', 'last_working_date' => $this->day(-5)]);
        $this->putJson('/api/employees/'.$s['employee']->id.'/department', ['department_id' => $s['finishing']->id])
            ->assertUnprocessable()->assertJsonPath('errors.department_id.0', 'Employment has ended; department history cannot be changed here.');
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $label = 'North'): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Garments '.$label, 'status' => 'Active']);
        $user = $this->signInFor($company, true, 'active', true);
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'LC-'.$label, 'display_name' => 'Operator '.$label]);
        $episode = EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $this->day(-60), 'last_working_date' => null, 'episode_status' => 'Open']);

        return [
            'company' => $company,
            'user' => $user,
            'employee' => $employee,
            'episode' => $episode,
            'sewing' => Department::query()->create(['company_id' => $company->id, 'name' => 'Sewing', 'status' => 'Active']),
            'finishing' => Department::query()->create(['company_id' => $company->id, 'name' => 'Finishing', 'status' => 'Active']),
            'branch' => \App\Models\Branch::query()->create(['company_id' => $company->id, 'name' => 'Gazipur Site', 'status' => 'Active']),
        ];
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, mixed>  $changes
     */
    private function recordFacts(array $s, array $changes, string $from): void
    {
        $this->postJson('/api/employees/'.$s['employee']->id.'/employment-assignments', ['effective_from' => $from, 'reason' => 'Synthetic placement'] + $changes)
            ->assertCreated();
    }

    private function episodes(): EmploymentEpisodeRegistry
    {
        return app(EmploymentEpisodeRegistry::class);
    }

    /**
     * @return array<string, mixed> validation errors from a refused call
     */
    private function refused(callable $work): array
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        $this->fail('The change should have been refused.');
    }

    private function day(int $offset): string
    {
        return Carbon::now('UTC')->startOfDay()->addDays($offset)->toDateString();
    }
}
