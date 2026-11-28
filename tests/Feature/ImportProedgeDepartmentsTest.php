<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\User;
use App\Organization\Legacy\ProedgeLegacyDepartmentSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B3A: hrms:import-proedge-departments. Every write happens inside
 * the DatabaseTransactions rollback of proedge_new_hrms_test.
 */
class ImportProedgeDepartmentsTest extends EmployeeDatabaseTestCase
{
    private const COMPANY = '01M4KG2364VXPYVZCM7HZTGPB1';

    private const EXPECTED = [
        '1' => ['Human Resources', 'Human Resources'],
        '2' => ['Operations', 'OP'],
        '3' => ['Finance & Admin', 'F&A'],
        '4' => ['Sourcing', 'S'],
        '5' => ['Customer Service Centre', 'CSC'],
        '6' => ['Field Operations', 'FO'],
    ];

    /** @var list<string> */
    private array $reports = [];

    /** True when the persistent test database already holds the six approved M4-B3G departments. */
    private bool $alreadyImported = false;

    private int $baselineDepartments = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
        $this->assertSame('24', Company::query()->find(self::COMPANY)?->source_key, 'The Pro-edge test company (catalog 24) must exist.');

        // The baseline must be either empty or exactly the six approved departments; anything else fails.
        $existing = Department::query()->where('company_id', self::COMPANY)->orderBy('source_key')->get();
        $this->baselineDepartments = $existing->count();
        if ($existing->isNotEmpty()) {
            $this->assertCount(6, $existing, 'Pro-edge must have either no departments or exactly the six imported ones.');
            foreach ($existing as $department) {
                $this->assertSame('legacy_proedge', $department->source_system);
                $this->assertArrayHasKey($department->source_key, self::EXPECTED);
                $this->assertSame(self::EXPECTED[$department->source_key], [$department->name, $department->code]);
                $this->assertSame('Active', $department->status);
            }
            $this->alreadyImported = true;
        }
    }

    /**
     * Tests that exercise the first import need a Pro-edge company without departments.
     * They are skipped, not weakened, once the approved import exists in the persistent database.
     */
    private function requireFreshCompany(): void
    {
        if ($this->alreadyImported) {
            $this->markTestSkipped('Needs a Pro-edge company without departments; the persistent test database already holds the six approved M4-B3G departments (Step 19B M4-B4A).');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->reports as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function test_a_dry_run_writes_nothing_and_plans_six_creates(): void
    {
        $audits = AuditEvent::query()->count();
        $report = $this->runImport([]);
        $this->assertSame(0, $report['exit']);
        $this->assertSame('dry_run', $report['json']['mode']);
        // Fresh company: six creates. After the approved import: the same six are recognised as matches.
        $this->assertSame($this->alreadyImported ? 0 : 6, $report['json']['summary']['create']);
        $this->assertSame($this->alreadyImported ? 6 : 0, $report['json']['summary']['match']);
        $this->assertSame(0, $report['json']['summary']['conflict'] + $report['json']['summary']['exception']);
        $this->assertSame($this->baselineDepartments, Department::query()->where('company_id', self::COMPANY)->count());
        $this->assertSame($audits, AuditEvent::query()->count());
        $this->assertFalse(config('attendance.employment_assignments.enabled'));
    }

    public function test_apply_creates_exactly_the_six_departments_with_audit_and_a_second_run_only_matches(): void
    {
        $this->requireFreshCompany();
        $actor = $this->actor();
        $report = $this->runImport(['--apply' => true, '--actor' => $actor->id]);
        $this->assertSame(0, $report['exit']);
        $this->assertCount(6, $report['json']['summary']['created_department_ids']);

        $departments = Department::query()->where('company_id', self::COMPANY)->orderBy('source_key')->get();
        $this->assertCount(6, $departments);
        foreach ($departments as $department) {
            [$name, $code] = self::EXPECTED[$department->source_key];
            $this->assertSame('legacy_proedge', $department->source_system);
            $this->assertSame($name, $department->name);
            $this->assertSame($code, $department->code);
            $this->assertSame('Active', $department->status);
            $event = AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_DEPARTMENT)->where('subject_id', $department->id)->sole();
            $this->assertSame(AuditEvent::ACTION_DEPARTMENT_CREATED, $event->action_kind);
            $this->assertSame($actor->id, $event->acting_user_id);
            $this->assertSame($department->source_key, $event->new_value['source_key']);
        }
        $before = $departments->map(fn (Department $d): array => $d->only(['id', 'name', 'code', 'status', 'updated_at']))->all();
        $audits = AuditEvent::query()->count();

        $again = $this->runImport(['--apply' => true, '--actor' => $actor->id]);
        $this->assertSame(0, $again['exit']);
        $this->assertSame(6, $again['json']['summary']['match']);
        $this->assertSame(0, $again['json']['summary']['create']);
        $this->assertSame([], $again['json']['summary']['created_department_ids']);
        $this->assertSame($audits, AuditEvent::query()->count());
        $after = Department::query()->where('company_id', self::COMPANY)->orderBy('source_key')->get()
            ->map(fn (Department $d): array => $d->only(['id', 'name', 'code', 'status', 'updated_at']))->all();
        $this->assertEquals($before, $after);
        $this->assertFalse(config('attendance.employment_assignments.enabled'));
    }

    public function test_any_conflict_blocks_the_whole_import_and_changes_nothing(): void
    {
        $actor = $this->actor();
        $other = Company::query()->create(['company_name' => 'Synthetic Other Company', 'status' => 'Active']);
        $cases = [
            'foreign source key' => fn () => (new Department)->forceFill(['company_id' => $other->id, 'name' => 'Foreign', 'status' => 'Active', 'source_system' => 'legacy_proedge', 'source_key' => '4'])->save(),
        ];
        // Name, code and changed-value collisions can only arise before the six departments exist.
        if (! $this->alreadyImported) {
            $cases += [
                'name' => fn () => Department::query()->create(['company_id' => self::COMPANY, 'name' => 'operations', 'status' => 'Active']),
                'code' => fn () => Department::query()->create(['company_id' => self::COMPANY, 'code' => 'F&A', 'name' => 'Synthetic Accounts', 'status' => 'Active']),
                'changed value' => fn () => (new Department)->forceFill(['company_id' => self::COMPANY, 'code' => 'CSC', 'name' => 'Customer Care', 'status' => 'Active', 'source_system' => 'legacy_proedge', 'source_key' => '5'])->save(),
            ];
        }
        foreach ($cases as $label => $seed) {
            DB::beginTransaction();
            try {
                $seed();
                $seeded = Department::query()->where('company_id', self::COMPANY)->get()->map->only(['id', 'name', 'code', 'status'])->all();
                $report = $this->runImport(['--apply' => true, '--actor' => $actor->id]);
                $this->assertSame(1, $report['exit'], $label);
                $this->assertSame([], $report['json']['summary']['created_department_ids'] ?? [], $label);
                $this->assertEquals($seeded, Department::query()->where('company_id', self::COMPANY)->get()->map->only(['id', 'name', 'code', 'status'])->all(), $label);
                $this->assertSame($this->baselineDepartments, AuditEvent::query()->where('action_kind', AuditEvent::ACTION_DEPARTMENT_CREATED)->where('company_id', self::COMPANY)->count(), $label);
            } finally {
                DB::rollBack();
            }
        }
    }

    public function test_missing_invalid_or_unauthorized_actors_are_refused(): void
    {
        $outsider = User::query()->create(['name' => 'Synthetic Outsider', 'email' => 'outsider-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        $noGrant = $this->actor(false);
        $inactive = $this->actor(true, 'inactive');
        foreach ([null, strtoupper((string) Str::ulid()), $outsider->id, $noGrant->id, $inactive->id] as $actorId) {
            $options = ['--apply' => true] + ($actorId === null ? [] : ['--actor' => $actorId]);
            $this->artisan('hrms:import-proedge-departments', $options)
                ->expectsOutputToContain('--apply needs --actor')
                ->assertExitCode(1);
        }
        $this->assertSame($this->baselineDepartments, Department::query()->where('company_id', self::COMPANY)->count());
    }

    public function test_a_failure_part_way_rolls_back_every_department_and_audit_write(): void
    {
        $this->requireFreshCompany();
        $actor = $this->actor();
        $audits = AuditEvent::query()->count();
        $real = new EmployeeAuditTrail;
        $calls = 0;
        $this->mock(EmployeeAuditTrail::class, function ($mock) use ($real, &$calls): void {
            $mock->shouldReceive('record')->andReturnUsing(function (...$args) use ($real, &$calls) {
                if (++$calls === 3) {
                    throw new \RuntimeException('Injected audit failure.');
                }

                return $real->record(...$args);
            });
        });
        $this->artisan('hrms:import-proedge-departments', ['--apply' => true, '--actor' => $actor->id])
            ->expectsOutputToContain('Injected audit failure.')
            ->assertExitCode(1);
        $this->assertSame(3, $calls);
        $this->assertSame(0, Department::query()->where('company_id', self::COMPANY)->count());
        $this->assertSame($audits, AuditEvent::query()->count());
    }

    public function test_the_command_refuses_other_databases_and_environments(): void
    {
        $connection = DB::connection();
        $connection->setDatabaseName('proedge_new_hrms');
        try {
            $this->artisan('hrms:import-proedge-departments')
                ->expectsOutputToContain('Refusing to run: the connection is not proedge_new_hrms_test.')
                ->assertExitCode(1);
        } finally {
            $connection->setDatabaseName('proedge_new_hrms_test');
        }

        $this->app['env'] = 'production';
        try {
            $this->artisan('hrms:import-proedge-departments', ['--apply' => true, '--actor' => $this->actor()->id])
                ->expectsOutputToContain('runs only when APP_ENV is local or testing')
                ->assertExitCode(1);
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame($this->baselineDepartments, Department::query()->where('company_id', self::COMPANY)->count());
    }

    public function test_the_source_manifest_cannot_be_bypassed(): void
    {
        // The reader's constants equal the approved Step 20J manifest entry.
        $manifest = collect((require base_path('tools/employee-classification/config/classification.php'))['sources'])
            ->firstWhere('relative_path', ProedgeLegacyDepartmentSource::RELATIVE_PATH);
        $this->assertSame($manifest['sha256'], ProedgeLegacyDepartmentSource::SHA256);
        $this->assertSame($manifest['bytes'], ProedgeLegacyDepartmentSource::BYTES);
        $this->assertSame(ProedgeLegacyDepartmentSource::SHA256, (new ProedgeLegacyDepartmentSource(dirname(base_path())))->verify()['sha256']);

        // A missing or altered file is refused before anything is parsed.
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hrms-m4b3a-'.Str::ulid();
        $file = $root.'/'.ProedgeLegacyDepartmentSource::RELATIVE_PATH;
        try {
            $this->assertRefused(fn () => (new ProedgeLegacyDepartmentSource($root))->read(), 'not present');
            mkdir(dirname($file), 0777, true);
            file_put_contents($file, str_repeat('x', ProedgeLegacyDepartmentSource::BYTES));
            $this->assertRefused(fn () => (new ProedgeLegacyDepartmentSource($root))->read(), 'does not match its approved manifest');
        } finally {
            @unlink($file);
            @rmdir(dirname($file));
            @rmdir(dirname($file, 2));
            @rmdir($root);
        }
    }

    private function actor(bool $grant = true, string $status = 'active'): User
    {
        $user = User::query()->create(['name' => 'Synthetic Importer', 'email' => 'importer-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create([
            'user_id' => $user->id,
            'company_id' => self::COMPANY,
            'status' => $status,
            'can_manage_employees' => false,
            'can_manage_organization_masters' => $grant,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{exit: int, json: array<string, mixed>}
     */
    private function runImport(array $options): array
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hrms-m4b3a-'.Str::ulid().'.json';
        $this->reports[] = $path;
        $exit = $this->artisan('hrms:import-proedge-departments', $options + ['--report' => $path])->run();
        $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

        return ['exit' => $exit, 'json' => is_array($json) ? $json : []];
    }

    private function assertRefused(callable $work, string $message): void
    {
        try {
            $work();
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail('The source should have been refused.');
    }
}
