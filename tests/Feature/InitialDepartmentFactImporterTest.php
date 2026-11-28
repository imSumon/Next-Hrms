<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Employees\EmploymentAssignmentRegistry;
use App\Employees\InitialDepartmentFactImporter;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\RosterMonth;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B4: initial department facts. Service behaviour uses an isolated
 * synthetic company; command tests on the real Pro-edge data use only the
 * read-only dry run and refusal paths. Everything is rolled back.
 */
class InitialDepartmentFactImporterTest extends EmployeeDatabaseTestCase
{
    private const SOURCE = 'synthetic_legacy';

    private const PROEDGE = '01M4KG2364VXPYVZCM7HZTGPB1';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_the_plan_classifies_every_employee_and_starts_facts_at_max_of_cutover_and_joining(): void
    {
        $s = $this->scenario();
        $rows = collect($this->importer()->plan($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']))->keyBy('employee_source_key');

        $expect = [
            'E1' => ['create', null], 'E2' => ['create', null], 'E3' => ['excluded', 'hr_confirmation_required'], 'E4' => ['create', null],
            'E5' => ['excluded', 'excluded_by_hr_decision'], 'E6' => ['excluded', 'closed_employment'], 'E7' => ['excluded', 'unresolved_employment_episode'],
            'E8' => ['excluded', 'missing_department'], 'E9' => ['excluded', 'invalid_or_inactive_department'], 'E10' => ['excluded', 'joins_after_today'],
            'E11' => ['excluded', 'hr_decision_department_mismatch'],
        ];
        foreach ($expect as $key => [$status, $reason]) {
            $this->assertSame($status, $rows[$key]['status'], $key);
            $this->assertSame($reason, $rows[$key]['reason'], $key);
        }
        $this->assertSame($this->day(-30), $rows['E1']['effective_from'], 'joined before the cut-over');
        $this->assertSame($this->day(-10), $rows['E2']['effective_from'], 'joined after the cut-over');
        $this->assertSame($s['departments']['2']->id, $rows['E1']['department_id']);
        $this->assertSame($s['departments']['3']->id, $rows['E2']['department_id']);
        $this->assertSame($s['departments']['1']->id, $rows['E4']['department_id']);
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
    }

    public function test_apply_records_migration_facts_with_audit_and_mirror_and_a_repeat_apply_only_matches(): void
    {
        $s = $this->scenario();
        $result = $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']);
        $this->assertCount(3, $result['created']);

        foreach (['E1' => ['2', -30], 'E2' => ['3', -10], 'E4' => ['1', -30]] as $key => [$department, $offset]) {
            $employee = $s['employees'][$key]->fresh();
            $fact = EmploymentAssignment::query()->where('employee_id', $employee->id)->sole();
            $this->assertSame('department', $fact->fact_kind);
            $this->assertSame('migration', $fact->source);
            $this->assertSame($s['departments'][$department]->id, $fact->department_id);
            $this->assertSame($this->day($offset), $fact->effective_from->toDateString());
            $this->assertNull($fact->effective_to);
            $this->assertSame($s['user']->id, $fact->created_by_user_id);
            $this->assertSame($fact->department_id, $employee->department_id, 'mirror');
            $this->assertSame(1, AuditEvent::query()->where('subject_id', $employee->id)->where('action_kind', AuditEvent::ACTION_EMPLOYMENT_ASSIGNMENT_STARTED)->count());
            $this->assertSame(1, AuditEvent::query()->where('subject_id', $employee->id)->where('action_kind', AuditEvent::ACTION_DEPARTMENT_ASSIGNED)->count());
        }
        foreach (['E3', 'E5', 'E6', 'E7', 'E8', 'E9', 'E10', 'E11'] as $key) {
            $this->assertSame(0, EmploymentAssignment::query()->where('employee_id', $s['employees'][$key]->id)->count(), $key);
            $this->assertNull($s['employees'][$key]->fresh()->department_id, $key);
        }

        $facts = EmploymentAssignment::query()->count();
        $audits = AuditEvent::query()->count();
        $again = $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']);
        $this->assertSame([], $again['created']);
        $this->assertSame(['match', 'match', 'match'], collect($again['plan'])->whereIn('employee_source_key', ['E1', 'E2', 'E4'])->pluck('status')->values()->all());
        $this->assertSame($facts, EmploymentAssignment::query()->count());
        $this->assertSame($audits, AuditEvent::query()->count());
    }

    public function test_existing_facts_or_a_different_mirror_block_the_whole_import(): void
    {
        $s = $this->scenario();
        app(EmploymentAssignmentRegistry::class)->record($s['company']->id, $s['employees']['E1']->id, $this->day(-50), 'Earlier placement', ['department_id' => $s['departments']['3']->id]);
        $rows = collect($this->importer()->plan($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']))->keyBy('employee_source_key');
        $this->assertSame(['conflict', 'existing_different_department'], [$rows['E1']['status'], $rows['E1']['reason']]);
        $this->assertRefused(fn () => $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']), 'conflicts');
        $this->assertSame(1, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());

        $other = $this->scenario('Mirror');
        $other['employees']['E2']->forceFill(['department_id' => $other['departments']['2']->id])->save();
        $rows = collect($this->importer()->plan($other['company']->id, self::SOURCE, $other['legacy'], ['1'], $this->day(-30), $other['decisions']))->keyBy('employee_source_key');
        $this->assertSame(['conflict', 'department_mirror_differs'], [$rows['E2']['status'], $rows['E2']['reason']]);
    }

    public function test_finalized_periods_and_locked_roster_months_from_the_start_date_block_the_import(): void
    {
        $s = $this->scenario();
        $period = AttendancePeriod::query()->create(['company_id' => $s['company']->id, 'period_start' => $this->day(-40), 'period_end' => $this->day(-20), 'period_state' => 'finalized', 'finalized_by_user_id' => $s['user']->id, 'finalized_at' => now()]);
        $rows = collect($this->importer()->plan($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']))->keyBy('employee_source_key');
        $this->assertSame('finalized_attendance_period', $rows['E1']['reason']);
        $this->assertRefused(fn () => $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']), 'conflicts');
        $period->update(['period_state' => 'open']);

        RosterMonth::query()->create(['company_id' => $s['company']->id, 'roster_month' => Carbon::now('UTC')->startOfMonth()->toDateString(), 'lock_state' => 'locked', 'locked_by_user_id' => $s['user']->id, 'locked_at' => now()]);
        $rows = collect($this->importer()->plan($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']))->keyBy('employee_source_key');
        $this->assertSame('locked_roster_month', $rows['E1']['reason']);
        $this->assertRefused(fn () => $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']), 'conflicts');
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
    }

    public function test_a_failure_part_way_rolls_back_every_fact_mirror_and_audit(): void
    {
        $s = $this->scenario();
        $audits = AuditEvent::query()->count();
        $real = new EmployeeAuditTrail;
        $calls = 0;
        $this->mock(EmployeeAuditTrail::class, function ($mock) use ($real, &$calls): void {
            $mock->shouldReceive('record')->andReturnUsing(function (...$args) use ($real, &$calls) {
                if (++$calls === 3) {
                    throw new RuntimeException('Injected audit failure.');
                }

                return $real->record(...$args);
            });
        });
        $this->assertRefused(fn () => $this->importer()->apply($s['company']->id, self::SOURCE, $s['legacy'], ['1'], $this->day(-30), $s['decisions']), 'Injected audit failure.');
        $this->assertSame(0, EmploymentAssignment::query()->where('company_id', $s['company']->id)->count());
        $this->assertNull($s['employees']['E1']->fresh()->department_id);
        $this->assertSame($audits, AuditEvent::query()->count());
    }

    public function test_hr_approval_artifacts_are_validated_strictly(): void
    {
        $s = $this->scenario();
        $valid = ['company_id' => $s['company']->id, 'cutover_date' => $this->day(-30), 'approved_by' => 'HR Lead (synthetic)', 'approved_at' => $this->day(-1),
            'decisions' => [['employee_source_key' => 'E4', 'department_source_key' => '1', 'decision' => 'include']]];
        $this->assertSame(['E4' => ['decision' => 'include', 'department_source_key' => '1']], $this->importer()->approvalDecisions($valid, $s['company']->id, $this->day(-30), $s['legacy']));

        $bad = [
            'other company' => ['company_id' => self::PROEDGE] + $valid,
            'other cut-over' => ['cutover_date' => $this->day(-29)] + $valid,
            'no decisions' => ['decisions' => null] + $valid,
            'unknown employee' => ['decisions' => [['employee_source_key' => 'NOPE', 'department_source_key' => '1', 'decision' => 'include']]] + $valid,
            'bad decision' => ['decisions' => [['employee_source_key' => 'E4', 'department_source_key' => '1', 'decision' => 'maybe']]] + $valid,
            'duplicate' => ['decisions' => [['employee_source_key' => 'E4', 'department_source_key' => '1', 'decision' => 'include'], ['employee_source_key' => 'E4', 'department_source_key' => '1', 'decision' => 'exclude']]] + $valid,
        ];
        foreach ($bad as $label => $artifact) {
            try {
                $this->importer()->approvalDecisions($artifact, $s['company']->id, $this->day(-30), $s['legacy']);
                $this->fail($label.' should be refused.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('HR approval artifact', $exception->getMessage(), $label);
            }
        }
    }

    public function test_the_command_dry_run_on_pro_edge_writes_nothing_and_needs_hr_approval_for_human_resources(): void
    {
        $facts = EmploymentAssignment::query()->count();
        $audits = AuditEvent::query()->count();
        $mirrors = Employee::query()->where('company_id', self::PROEDGE)->whereNotNull('department_id')->count();
        $report = $this->report();
        $this->artisan('hrms:import-proedge-initial-departments', ['--cutover' => $this->day(-1), '--report' => $report])->assertExitCode(0);

        $json = json_decode((string) file_get_contents($report), true);
        $this->assertSame('dry_run', $json['mode']);
        $this->assertSame(160, $json['summary']['employees']);
        $this->assertSame(14, $json['summary']['create']);
        $this->assertSame(0, $json['summary']['conflict']);
        $this->assertSame(30, $json['summary']['reasons']['hr_confirmation_required']);
        $this->assertSame($facts, EmploymentAssignment::query()->count());
        $this->assertSame($audits, AuditEvent::query()->count());
        $this->assertSame($mirrors, Employee::query()->where('company_id', self::PROEDGE)->whereNotNull('department_id')->count());
        $this->assertFalse(config('attendance.employment_assignments.enabled'));
    }

    public function test_the_command_refuses_bad_input_targets_and_actors_before_any_write(): void
    {
        $facts = EmploymentAssignment::query()->count();
        $cases = [
            [[], '--cutover is required'],
            [['--cutover' => '2026-02-30'], '--cutover is required'],
            [['--cutover' => $this->day(5)], 'cannot be later'],
            [['--cutover' => $this->day(-1), '--company' => strtoupper((string) Str::ulid())], 'Only the Pro-edge company'],
            [['--cutover' => $this->day(-1), '--apply' => true], '--apply needs --actor'],
            [['--cutover' => $this->day(-1), '--apply' => true, '--actor' => $this->proEdgeMember(false)->id], '--apply needs --actor'],
            [['--cutover' => $this->day(-1), '--hr-approval' => $this->artifact(['company_id' => strtoupper((string) Str::ulid()), 'cutover_date' => $this->day(-1), 'approved_by' => 'x', 'approved_at' => $this->day(-1), 'decisions' => []])], 'another company'],
        ];
        foreach ($cases as [$options, $message]) {
            $this->artisan('hrms:import-proedge-initial-departments', $options)->expectsOutputToContain($message)->assertExitCode(1);
        }
        $connection = DB::connection();
        $connection->setDatabaseName('proedge_new_hrms');
        try {
            $this->artisan('hrms:import-proedge-initial-departments', ['--cutover' => $this->day(-1)])
                ->expectsOutputToContain('Refusing to run')->assertExitCode(1);
        } finally {
            $connection->setDatabaseName('proedge_new_hrms_test');
        }
        $this->assertSame($facts, EmploymentAssignment::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $label = 'North'): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Initial Facts '.$label, 'status' => 'Active']);
        $user = $this->signInFor($company, true, 'active', true);
        $departments = [];
        foreach (['1' => 'Human Resources', '2' => 'Operations', '3' => 'Finance'] as $key => $name) {
            $departments[$key] = (new Department)->forceFill(['company_id' => $company->id, 'name' => $name, 'status' => 'Active', 'source_system' => self::SOURCE, 'source_key' => $key]);
            $departments[$key]->save();
        }
        $spec = [
            'E1' => ['Open', -100, '2'], 'E2' => ['Open', -10, '3'], 'E3' => ['Open', -100, '1'], 'E4' => ['Open', -100, '1'],
            'E5' => ['Open', -100, '2'], 'E6' => ['separated', -100, '2'], 'E7' => [null, null, '2'], 'E8' => ['Open', -100, null],
            'E9' => ['Open', -100, '9'], 'E10' => ['Open', 5, '2'], 'E11' => ['Open', -100, '1'],
        ];
        $employees = [];
        $legacy = [];
        foreach ($spec as $key => [$status, $joining, $department]) {
            $employee = (new Employee)->forceFill(['company_id' => $company->id, 'employee_code' => 'IF-'.$label.'-'.$key, 'display_name' => 'Synthetic '.$key, 'source_system' => self::SOURCE, 'source_key' => $key]);
            $employee->save();
            $employees[$key] = $employee;
            $legacy[$key] = $department;
            if ($status !== null) {
                EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $this->day($joining),
                    'last_working_date' => $status === 'Open' ? null : $this->day(-20), 'episode_status' => $status]);
            }
        }

        return ['company' => $company, 'user' => $user, 'departments' => $departments, 'employees' => $employees, 'legacy' => $legacy, 'decisions' => [
            'E4' => ['decision' => 'include', 'department_source_key' => '1'],
            'E5' => ['decision' => 'exclude', 'department_source_key' => '2'],
            'E11' => ['decision' => 'include', 'department_source_key' => '2'],
        ]];
    }

    private function importer(): InitialDepartmentFactImporter
    {
        return app(InitialDepartmentFactImporter::class);
    }

    private function day(int $offset): string
    {
        return Carbon::now('UTC')->startOfDay()->addDays($offset)->toDateString();
    }

    private function proEdgeMember(bool $manageEmployees): User
    {
        $user = User::query()->create(['name' => 'Synthetic Pro-edge Member', 'email' => 'member-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => self::PROEDGE, 'status' => 'active', 'can_manage_employees' => $manageEmployees, 'can_manage_organization_masters' => true]);

        return $user;
    }

    private function report(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hrms-m4b4-'.Str::ulid().'.json';
        $this->files[] = $path;

        return $path;
    }

    /**
     * @param  array<string, mixed>  $artifact
     */
    private function artifact(array $artifact): string
    {
        $path = $this->report();
        file_put_contents($path, json_encode($artifact));

        return $path;
    }

    private function assertRefused(callable $work, string $message): void
    {
        try {
            $work();
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail('The import should have been refused.');
    }
}
