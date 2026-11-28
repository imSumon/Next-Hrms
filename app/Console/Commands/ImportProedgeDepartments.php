<?php

namespace App\Console\Commands;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\User;
use App\Organization\Legacy\ProedgeLegacyDepartmentSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Step 19B M4-B3: company-scoped Pro-edge department master import.
 *
 * Dry run by default (READ ONLY transaction, no writes). --apply needs a
 * separate approval, an --actor who may manage organization masters, and a
 * plan with no conflicts or exceptions. Departments are matched by
 * source_system + source_key, so repeated runs only report matches. Existing
 * department values are never changed. Test database only.
 */
class ImportProedgeDepartments extends Command
{
    private const TARGET_DATABASE = 'proedge_new_hrms_test';

    private const COMPANY_ID = '01M4KG2364VXPYVZCM7HZTGPB1';

    private const COMPANY_SOURCE_KEY = '24';

    private const SOURCE_SYSTEM = 'legacy_proedge';

    protected $signature = 'hrms:import-proedge-departments
        {--apply : Write the planned departments (requires separate approval)}
        {--actor= : User ULID recorded as the acting user when applying}
        {--report= : Write the JSON report to this new file path}';

    protected $description = 'Plan (default) or apply the Pro-edge legacy department master import into proedge_new_hrms_test only.';

    public function handle(): int
    {
        if (! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This command runs only when APP_ENV is local or testing.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        try {
            $this->assertTarget();
            $source = new ProedgeLegacyDepartmentSource(dirname(base_path()));
            $verified = $source->verify();
            $legacy = $source->read();

            if (! $apply) {
                DB::beginTransaction();
                DB::statement('SET TRANSACTION READ ONLY');
                try {
                    $plan = $this->plan($legacy);
                } finally {
                    DB::rollBack();
                }
                $report = $this->report('dry_run', $verified, $legacy, $plan, []);
            } else {
                $report = $this->apply($verified, $legacy);
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['action', 'source_key', 'name', 'code', 'status', 'employees', 'detail'], array_map(fn (array $row): array => [
            $row['action'], $row['source_key'], $row['name'], $row['code'] ?? '', $row['status'], $row['employees_referencing'], $row['detail'] ?? '',
        ], $report['records']));
        $this->line(json_encode($report['summary'], JSON_UNESCAPED_SLASHES));
        $path = $this->option('report');
        if (is_string($path) && $path !== '') {
            if (file_exists($path)) {
                $this->error('The report path already exists; nothing was overwritten.');

                return self::FAILURE;
            }
            file_put_contents($path, json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->info('Report written to '.$path);
        }

        return $report['summary']['blocked'] ? self::FAILURE : self::SUCCESS;
    }

    private function assertTarget(): void
    {
        $configured = DB::connection()->getDatabaseName();
        $actual = DB::selectOne('select current_database() as d')->d;
        if (DB::connection()->getDriverName() !== 'pgsql' || $configured !== self::TARGET_DATABASE || $actual !== self::TARGET_DATABASE) {
            throw new RuntimeException('Refusing to run: the connection is not '.self::TARGET_DATABASE.'.');
        }
    }

    /**
     * @param  array{departments: list<array<string, ?string>>, references: array<string, int>, employees: int}  $legacy
     * @return list<array<string, mixed>>
     */
    private function plan(array $legacy): array
    {
        $company = Company::query()->find(self::COMPANY_ID);
        if (! $company instanceof Company || $company->source_key !== self::COMPANY_SOURCE_KEY) {
            throw new RuntimeException('The target company does not match the approved catalog 24 crosswalk.');
        }
        $existing = Department::query()->where('company_id', self::COMPANY_ID)->get();
        $foreignBySourceKey = Department::query()
            ->where('company_id', '!=', self::COMPANY_ID)
            ->where('source_system', self::SOURCE_SYSTEM)
            ->pluck('company_id', 'source_key');

        $inScope = array_values(array_filter($legacy['departments'], fn (array $d): bool => (string) $d['company_id'] === ProedgeLegacyDepartmentSource::LEGACY_COMPANY_ID));
        $codeCount = [];
        $nameCount = [];
        foreach ($inScope as $d) {
            $code = $this->code($d['department_code']);
            if ($code !== null) {
                $codeCount[mb_strtolower($code)] = ($codeCount[mb_strtolower($code)] ?? 0) + 1;
            }
            $nameCount[mb_strtolower(trim((string) $d['department_name']))] = ($nameCount[mb_strtolower(trim((string) $d['department_name']))] ?? 0) + 1;
        }

        $records = [];
        foreach ($legacy['departments'] as $d) {
            $key = (string) $d['id'];
            $name = trim((string) $d['department_name']);
            $code = $this->code($d['department_code']);
            $row = [
                'source_system' => self::SOURCE_SYSTEM,
                'source_key' => $key,
                'name' => $name,
                'code' => $code,
                'status' => (string) $d['active'] === '1' ? 'Active' : 'withdrawn',
                'legacy_company_id' => (string) $d['company_id'],
                'employees_referencing' => $legacy['references'][$key] ?? 0,
            ];
            $matchRow = $existing->first(fn (Department $t): bool => $t->source_system === self::SOURCE_SYSTEM && $t->source_key === $key);
            [$action, $detail, $targetId] = match (true) {
                $row['legacy_company_id'] !== ProedgeLegacyDepartmentSource::LEGACY_COMPANY_ID => ['exception', 'Legacy department belongs to another legacy company.', null],
                $name === '' => ['exception', 'Legacy department name is empty.', null],
                ($nameCount[mb_strtolower($name)] ?? 0) > 1 => ['exception', 'Duplicate department name in the legacy source.', null],
                $code !== null && ($codeCount[mb_strtolower($code)] ?? 0) > 1 => ['exception', 'Duplicate department code in the legacy source.', null],
                isset($foreignBySourceKey[$key]) => ['conflict', 'This legacy source key is already used by a department of another company.', null],
                $matchRow instanceof Department => $this->compare($matchRow, $row),
                $code !== null && $existing->contains(fn (Department $t): bool => $t->code === $code) => ['conflict', 'Another department of this company already uses this code.', null],
                $existing->contains(fn (Department $t): bool => mb_strtolower(trim($t->name)) === mb_strtolower($name)) => ['conflict', 'Another department of this company already has this name.', null],
                default => ['create', null, null],
            };
            $records[] = $row + ['action' => $action, 'detail' => $detail, 'target_department_id' => $targetId];
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function compare(Department $target, array $row): array
    {
        $differences = [];
        foreach (['name', 'code', 'status'] as $field) {
            if ($target->getAttribute($field) !== $row[$field]) {
                $differences[] = $field;
            }
        }

        return $differences === []
            ? ['match', null, $target->id]
            : ['conflict', 'Existing department differs in: '.implode(', ', $differences).'. Not changed automatically.', $target->id];
    }

    private function code(?string $value): ?string
    {
        $code = trim((string) $value);

        return $code === '' ? null : $code;
    }

    /**
     * @param  array{path: string, bytes: int, sha256: string}  $verified
     * @param  array{departments: list<array<string, ?string>>, references: array<string, int>, employees: int}  $legacy
     * @return array<string, mixed>
     */
    private function apply(array $verified, array $legacy): array
    {
        $actorId = (string) $this->option('actor');
        $actor = $actorId === '' ? null : User::query()->find($actorId);
        $allowed = $actor instanceof User && CompanyMembership::query()
            ->where('user_id', $actor->id)
            ->where('company_id', self::COMPANY_ID)
            ->where('status', 'active')
            ->where('can_manage_organization_masters', true)
            ->exists();
        if (! $allowed) {
            throw new RuntimeException('--apply needs --actor: an active member allowed to manage organization masters of the company.');
        }
        Auth::setUser($actor);

        return DB::transaction(function () use ($verified, $legacy): array {
            $this->assertTarget();
            // Serializes concurrent runs for this company.
            Company::query()->whereKey(self::COMPANY_ID)->lockForUpdate()->first();
            $plan = $this->plan($legacy);
            if (collect($plan)->contains(fn (array $row): bool => in_array($row['action'], ['conflict', 'exception'], true))) {
                throw new RuntimeException('The plan has conflicts or exceptions. Nothing was written.');
            }
            $created = [];
            foreach ($plan as $index => $row) {
                if ($row['action'] !== 'create') {
                    continue;
                }
                $department = (new Department)->forceFill([
                    'company_id' => self::COMPANY_ID,
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'status' => $row['status'],
                    'source_system' => $row['source_system'],
                    'source_key' => $row['source_key'],
                ]);
                $department->save();
                app(EmployeeAuditTrail::class)->record(self::COMPANY_ID, AuditEvent::SUBJECT_DEPARTMENT, $department->id, AuditEvent::ACTION_DEPARTMENT_CREATED, null, [
                    'code' => $row['code'], 'name' => $row['name'], 'status' => $row['status'],
                    'source_system' => $row['source_system'], 'source_key' => $row['source_key'],
                ], 'Pro-edge legacy department master import (Step 19B M4-B3).');
                $plan[$index]['target_department_id'] = $department->id;
                $created[] = $department->id;
            }
            $after = $this->plan($legacy);
            if (collect($after)->contains(fn (array $row): bool => $row['action'] !== 'match')) {
                throw new RuntimeException('Post-import verification failed. Nothing was written.');
            }

            return $this->report('apply', $verified, $legacy, $plan, $created);
        });
    }

    /**
     * @param  array{path: string, bytes: int, sha256: string}  $verified
     * @param  array{departments: list<array<string, ?string>>, references: array<string, int>, employees: int}  $legacy
     * @param  list<array<string, mixed>>  $plan
     * @param  list<string>  $created
     * @return array<string, mixed>
     */
    private function report(string $mode, array $verified, array $legacy, array $plan, array $created): array
    {
        $counts = array_count_values(array_map(fn (array $row): string => $row['action'], $plan));

        return [
            'report' => 'Step 19B M4-B3 Pro-edge department master import',
            'mode' => $mode,
            'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => $verified + ['manifest_match' => true, 'legacy_company_id' => ProedgeLegacyDepartmentSource::LEGACY_COMPANY_ID],
            'target' => ['database' => self::TARGET_DATABASE, 'company_id' => self::COMPANY_ID, 'catalog_company_id' => self::COMPANY_SOURCE_KEY],
            'summary' => [
                'legacy_departments' => count($legacy['departments']),
                'legacy_employees' => $legacy['employees'],
                'create' => $counts['create'] ?? 0,
                'match' => $counts['match'] ?? 0,
                'conflict' => $counts['conflict'] ?? 0,
                'exception' => $counts['exception'] ?? 0,
                'created_department_ids' => $created,
                'blocked' => ($counts['conflict'] ?? 0) + ($counts['exception'] ?? 0) > 0,
            ],
            'records' => $plan,
        ];
    }
}
