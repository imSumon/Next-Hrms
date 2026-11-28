<?php

namespace App\Console\Commands;

use App\Employees\EmploymentAssignmentRegistry;
use App\Employees\InitialDepartmentApprovalRegistry;
use App\Employees\InitialDepartmentFactImporter;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Organization\Legacy\ProedgeLegacyDepartmentSource;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Step 19B M4-B4: initial Pro-edge department facts at a cut-over date.
 *
 * Dry run by default (READ ONLY transaction). --apply needs an --actor with
 * employee management for Pro-edge, a recorded HR approval (--approval) of the
 * exact decision file (--hr-approval, verified by SHA-256) made by another,
 * still-authorized user, and a plan without conflicts. Legacy department 1
 * (Human Resources) is included only when that file says "include" for the
 * employee. proedge_new_hrms_test only.
 */
class ImportProedgeInitialDepartmentFacts extends Command
{
    private const TARGET_DATABASE = 'proedge_new_hrms_test';

    private const COMPANY_ID = '01M4KG2364VXPYVZCM7HZTGPB1';

    private const SOURCE_SYSTEM = 'legacy_proedge';

    /** Legacy department keys whose mappings need an explicit HR "include" decision (M4-B3H). */
    private const CONFIRMATION_REQUIRED = ['1'];

    protected $signature = 'hrms:import-proedge-initial-departments
        {--cutover= : Cut-over date (YYYY-MM-DD), required}
        {--company= : Must be the Pro-edge company id when given}
        {--hr-approval= : Path to the HR decision JSON file}
        {--approval= : Recorded HR approval id of that exact file (required with --apply)}
        {--apply : Write the planned facts (requires separate approval)}
        {--actor= : User ULID with employee management for Pro-edge (required with --apply)}
        {--report= : Write the JSON report to this new file path}';

    protected $description = 'Plan (default) or apply initial Pro-edge department facts at a cut-over date in proedge_new_hrms_test only.';

    public function handle(InitialDepartmentFactImporter $importer, EmploymentAssignmentRegistry $assignments, InitialDepartmentApprovalRegistry $approvals): int
    {
        try {
            if (! $this->laravel->environment(['local', 'testing'])) {
                throw new RuntimeException('This command runs only when APP_ENV is local or testing.');
            }
            $this->assertTarget();
            $company = $this->option('company');
            if ($company !== null && $company !== self::COMPANY_ID) {
                throw new RuntimeException('Only the Pro-edge company is in scope.');
            }
            $cutover = $this->cutover($assignments);
            $source = new ProedgeLegacyDepartmentSource(dirname(base_path()));
            $verified = $source->verify();
            $legacy = $source->read()['employee_departments'];
            [$decisions, $approval] = $this->approval($importer, $cutover, $legacy);

            if (! $this->option('apply')) {
                DB::beginTransaction();
                DB::statement('SET TRANSACTION READ ONLY');
                try {
                    $plan = $importer->plan(self::COMPANY_ID, self::SOURCE_SYSTEM, $legacy, self::CONFIRMATION_REQUIRED, $cutover, $decisions);
                } finally {
                    DB::rollBack();
                }
                $created = [];
                $mode = 'dry_run';
            } else {
                $this->authorizeActor();
                // A trusted, recorded HR approval of this exact file is required; the file alone proves nothing.
                $approvalId = (string) $this->option('approval');
                $file = $this->option('hr-approval');
                if ($approvalId === '' || ! is_string($file) || $file === '') {
                    throw new RuntimeException('--apply needs --approval=<recorded approval id> and --hr-approval=<the exact approved file>.');
                }
                $result = $approvals->applyApproved(self::COMPANY_ID, $approvalId, (string) file_get_contents($file), $cutover);
                [$plan, $created, $mode] = [$result['plan'], $result['created'], 'apply'];
                $approval = ($approval ?? []) + ['recorded_approval' => $result['approval']];
            }
        } catch (RuntimeException|ValidationException $exception) {
            $this->error($exception instanceof ValidationException ? implode(' ', $exception->validator->errors()->all()) : $exception->getMessage());

            return self::FAILURE;
        }

        $summary = array_count_values(array_map(fn (array $row): string => $row['status'], $plan));
        $reasons = array_count_values(array_filter(array_map(fn (array $row): ?string => $row['reason'], $plan)));
        $report = [
            'report' => 'Step 19B M4-B4 initial Pro-edge department facts',
            'mode' => $mode,
            'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'target' => ['database' => self::TARGET_DATABASE, 'company_id' => self::COMPANY_ID, 'source_system' => self::SOURCE_SYSTEM],
            'source' => $verified,
            'cutover_date' => $cutover,
            'hr_approval' => $approval,
            'summary' => [
                'employees' => count($plan),
                'create' => $summary['create'] ?? 0,
                'match' => $summary['match'] ?? 0,
                'excluded' => $summary['excluded'] ?? 0,
                'conflict' => $summary['conflict'] ?? 0,
                'reasons' => $reasons,
                'created_assignment_ids' => $created,
                'blocked' => ($summary['conflict'] ?? 0) > 0,
            ],
            'rows' => $plan,
        ];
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
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== self::TARGET_DATABASE
            || DB::selectOne('select current_database() as d')->d !== self::TARGET_DATABASE) {
            throw new RuntimeException('Refusing to run: the connection is not '.self::TARGET_DATABASE.'.');
        }
    }

    private function cutover(EmploymentAssignmentRegistry $assignments): string
    {
        $value = (string) $this->option('cutover');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->toDateString() !== $value) {
            throw new RuntimeException('--cutover is required as a real date (YYYY-MM-DD).');
        }
        [$today] = $assignments->today(self::COMPANY_ID);
        if ($value > $today) {
            throw new RuntimeException('The cut-over date cannot be later than the company\'s today ('.$today.').');
        }

        return $value;
    }

    /**
     * @param  array<string, ?string>  $legacy
     * @return array{0: array<string, array{decision: string, department_source_key: string}>, 1: ?array<string, mixed>}
     */
    private function approval(InitialDepartmentFactImporter $importer, string $cutover, array $legacy): array
    {
        $path = $this->option('hr-approval');
        if (! is_string($path) || $path === '') {
            return [[], null];
        }
        if (! is_file($path)) {
            throw new RuntimeException('The HR approval artifact does not exist.');
        }
        $artifact = json_decode((string) file_get_contents($path), true);
        if (! is_array($artifact)) {
            throw new RuntimeException('The HR approval artifact is not valid JSON.');
        }
        $decisions = $importer->approvalDecisions($artifact, self::COMPANY_ID, $cutover, $legacy);

        return [$decisions, [
            'path' => $path,
            'sha256' => strtoupper((string) hash_file('sha256', $path)),
            // Approver identity is not read from the file; see recorded_approval on apply.
            'decisions' => count($decisions),
        ]];
    }

    private function authorizeActor(): void
    {
        $actorId = (string) $this->option('actor');
        $actor = $actorId === '' ? null : User::query()->find($actorId);
        $allowed = $actor instanceof User && CompanyMembership::query()
            ->where('user_id', $actor->id)
            ->where('company_id', self::COMPANY_ID)
            ->where('status', 'active')
            ->where('can_manage_employees', true)
            ->exists();
        if (! $allowed) {
            throw new RuntimeException('--apply needs --actor: an active Pro-edge member allowed to manage employees.');
        }
        Auth::setUser($actor);
    }
}
