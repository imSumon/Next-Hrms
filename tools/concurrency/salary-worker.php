<?php

/**
 * PAY-M1a-C2: one independent application worker for the salary concurrency harness.
 *
 * Started only by salary-concurrency.php as "php salary-worker.php A|B". It boots
 * Laravel against proedge_new_hrms_concurrency only, verifies the configured and
 * live database identity, then reads one JSON command per line on stdin and
 * writes one JSON result per line on stdout.
 *
 * Safe output only: outcome class, approved application message or field names,
 * a validated SQLSTATE, synthetic IDs and elapsed time. Never raw exception
 * messages, SQL, bindings, stack traces or salary amounts.
 *
 * NOT an HTTP request path: worker A may keep an outer transaction open after a
 * real registry call so that its locks stay held (the registry then runs in a
 * savepoint). Deferred constraints are checked when that outer transaction commits.
 */

declare(strict_types=1);

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmployeeSalaryAssignmentLine;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\User;
use App\Payroll\SalaryAssignmentRegistry;
use App\Payroll\SalaryLockTimeout;
use App\Payroll\SalaryStructureRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

const TARGET_DATABASE = 'proedge_new_hrms_concurrency';

const OUTCOMES = ['ok', 'conflict', 'validation', 'db_error', 'error', 'refused'];

$workerId = $argv[1] ?? '';

function emit(array $data): void
{
    fwrite(STDOUT, json_encode($data, JSON_UNESCAPED_SLASHES)."\n");
    fflush(STDOUT);
}

if (preg_match('/^[AB]$/', $workerId) !== 1) {
    emit(['seq' => 0, 'outcome' => 'refused', 'reason' => 'worker id']);
    exit(2);
}

// 1. Environment must already select the concurrency database, before the application boots.
$environmentOk = getenv('DB_CONNECTION') === 'pgsql' && getenv('DB_HOST') === '127.0.0.1' && getenv('DB_PORT') === '5432'
    && getenv('DB_DATABASE') === TARGET_DATABASE && in_array(getenv('DB_URL'), [false, ''], true)
    && getenv('HRMS_TEST_DATABASE_ONLY') === false && getenv('HRMS_DEVICE_LOG_FIXTURE') === false;
if (! $environmentOk) {
    emit(['seq' => 0, 'worker' => $workerId, 'outcome' => 'refused', 'reason' => 'environment']);
    exit(3);
}

$base = dirname(__DIR__, 2);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// 2. Pin the connection in code as well, then verify configuration and the live server.
config([
    'database.default' => 'pgsql',
    'database.connections.pgsql.url' => null,
    'database.connections.pgsql.host' => '127.0.0.1',
    'database.connections.pgsql.port' => '5432',
    'database.connections.pgsql.database' => TARGET_DATABASE,
    'database.connections.pgsql.application_name' => 'next-hrms-salary-conc-'.$workerId,
    'logging.default' => 'null',
]);
DB::purge('pgsql');

$live = DB::selectOne("select current_database() d, inet_server_addr()::text a, inet_server_port() p, pg_backend_pid() pid, current_setting('lock_timeout') lt");
$identityOk = config('database.connections.pgsql.database') === TARGET_DATABASE && config('database.connections.pgsql.driver') === 'pgsql'
    && $live->d === TARGET_DATABASE && str_starts_with((string) $live->a, '127.0.0.1') && (int) $live->p === 5432;
if (! $identityOk) {
    emit(['seq' => 0, 'worker' => $workerId, 'outcome' => 'refused', 'reason' => 'database identity']);
    exit(4);
}
emit(['seq' => 0, 'worker' => $workerId, 'outcome' => 'ok', 'database' => $live->d, 'address' => $live->a, 'port' => (int) $live->p, 'pid' => (int) $live->pid, 'lock_timeout' => $live->lt]);

function sqlState(Throwable $error): ?string
{
    if ($error instanceof DeadlockException && $error->getPrevious() !== null) {
        return sqlState($error->getPrevious());
    }
    if ($error instanceof QueryException || $error instanceof PDOException) {
        $state = is_array($error->errorInfo ?? null) ? ($error->errorInfo[0] ?? null) : null;
        $state = is_string($state) ? $state : (string) $error->getCode();

        return preg_match('/^[0-9A-Z]{5}$/', $state) === 1 ? $state : null;
    }

    return null;
}

/**
 * Runs one operation and classifies the result without exposing raw exception content.
 */
function classify(callable $operation): array
{
    try {
        $result = $operation();
        $result = is_array($result) ? $result : [];
        // PAY-M1a-C2-F1: an explicit outcome from the operation (for example db_error from a raw transaction) is
        // authoritative and is never overwritten by a default. An unknown outcome is reported as an error.
        if (array_key_exists('outcome', $result)) {
            return in_array($result['outcome'], OUTCOMES, true) ? $result : ['outcome' => 'error', 'class' => 'UnknownOutcome'];
        }

        return array_merge($result, ['outcome' => 'ok']);
    } catch (ConflictHttpException $e) {
        return ['outcome' => 'conflict', 'status' => 409, 'message' => $e->getMessage()];
    } catch (ValidationException $e) {
        return ['outcome' => 'validation', 'status' => 422, 'fields' => array_keys($e->errors()), 'messages' => array_values(array_unique(Arr::flatten($e->errors())))];
    } catch (QueryException|PDOException $e) {
        return ['outcome' => 'db_error', 'sqlstate' => sqlState($e)];
    } catch (Throwable $e) {
        return ['outcome' => 'error', 'class' => class_basename($e)];
    }
}

function requireOpenTransaction(): void
{
    if (DB::transactionLevel() < 1) {
        throw new LogicException('An open harness transaction is required.');
    }
}

/**
 * Runs statements in a raw transaction (no Laravel transaction counter) and always ends it.
 * $commit: true commits (a deferred-constraint failure is reported at the commit boundary), false rolls back.
 */
function rawTransaction(callable $work, bool $commit): array
{
    if (DB::transactionLevel() !== 0) {
        throw new LogicException('Raw transactions need no open harness transaction.');
    }
    DB::unprepared('BEGIN');
    try {
        $work();
    } catch (QueryException|PDOException $e) {
        DB::unprepared('ROLLBACK');

        return ['outcome' => 'db_error', 'stage' => 'statement', 'sqlstate' => sqlState($e)];
    } catch (Throwable $e) {
        DB::unprepared('ROLLBACK');

        return ['outcome' => 'error', 'stage' => 'statement', 'class' => class_basename($e)];
    }
    if (! $commit) {
        DB::unprepared('ROLLBACK');

        return ['outcome' => 'ok', 'stage' => 'rolled_back'];
    }
    try {
        DB::unprepared('COMMIT');
    } catch (QueryException|PDOException $e) {
        // PostgreSQL ends a transaction whose COMMIT fails; nothing is left open.
        return ['outcome' => 'db_error', 'stage' => 'commit', 'sqlstate' => sqlState($e)];
    }

    return ['outcome' => 'ok', 'stage' => 'committed'];
}

function assignmentResult(EmployeeSalaryAssignment $assignment): array
{
    return ['assignment_id' => $assignment->id, 'version' => (int) $assignment->version];
}

/**
 * @param  list<string>  $employeeKeys  only the employees the selected scenarios need
 */
function fixtures(string $tag, array $employeeKeys): array
{
    $structure = app(SalaryStructureRegistry::class);

    return DB::transaction(function () use ($tag, $employeeKeys, $structure): array {
        $company = Company::query()->create(['company_name' => 'Synthetic Concurrency '.$tag, 'status' => 'Active']);
        $user = User::query()->create([
            'name' => 'Synthetic Concurrency Actor',
            'email' => 'salary-concurrency-'.strtolower($tag).'@example.test',
            'password' => Str::random(40),
        ]);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false]);
        Auth::setUser($user);

        $subcategories = [];
        foreach (['FIX' => 'earning', 'ALW' => 'earning', 'DED' => 'deduction', 'S5C' => 'earning', 'S5D' => 'earning'] as $key => $kind) {
            $subcategories[$key] = $structure->createSubcategory($company->id, ['kind' => $kind, 'code' => $key.'_'.$tag, 'name' => 'Synthetic '.$key, 'display_order' => 0])->id;
        }
        $heads = [];
        foreach ([
            'BASIC' => ['FIX', 'fixed_pay'], 'HOUSE' => ['ALW', 'allowance'], 'H5A' => ['ALW', 'allowance'], 'H5B' => ['ALW', 'allowance'],
            'H5C' => ['S5C', 'allowance'], 'H5D' => ['S5D', 'allowance'], 'H5E' => ['ALW', 'allowance'], 'H7' => ['ALW', 'allowance'],
            'FDED' => ['DED', 'fixed_deduction'],
        ] as $key => [$subcategory, $purpose]) {
            $heads[$key] = $structure->createHead($company->id, [
                'subcategory_id' => $subcategories[$subcategory], 'code' => $key.'_'.$tag, 'name' => 'Synthetic '.$key,
                'purpose' => $purpose, 'calculation' => PayComponent::CALCULATION_FIXED_MONTHLY, 'display_order' => 0,
            ])->id;
        }
        $employees = [];
        foreach ($employeeKeys as $key) {
            if (preg_match('/^C\d{2}[A-Z]?$/', (string) $key) !== 1) {
                throw new LogicException('Invalid fixture employee key.');
            }
            $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-CONC-'.$tag.'-'.$key, 'display_name' => 'Synthetic Concurrency '.$key]);
            $episode = EmploymentEpisode::query()->create([
                'company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => '2026-01-01', 'last_working_date' => null, 'episode_status' => 'Open',
            ]);
            $employees[$key] = ['employee_id' => $employee->id, 'episode_id' => $episode->id];
        }

        return ['company_id' => $company->id, 'user_id' => $user->id, 'subcategories' => $subcategories, 'heads' => $heads, 'employees' => $employees];
    });
}

function run(string $op, array $a): array
{
    $assignments = app(SalaryAssignmentRegistry::class);
    $structure = app(SalaryStructureRegistry::class);

    return match ($op) {
        'state' => classify(function (): array {
            $row = DB::selectOne("select current_database() d, pg_backend_pid() pid, current_setting('lock_timeout') lt");

            return ['database' => $row->d, 'pid' => (int) $row->pid, 'lock_timeout' => $row->lt, 'transaction_level' => DB::transactionLevel()];
        }),
        'fixture' => classify(fn (): array => ['fixtures' => fixtures((string) $a['tag'], array_values((array) $a['employees']))]),
        'actor' => classify(function () use ($a): array {
            Auth::setUser(User::query()->findOrFail((string) $a['user_id']));

            return [];
        }),
        'begin' => classify(function (): array {
            DB::beginTransaction();

            return ['transaction_level' => DB::transactionLevel()];
        }),
        'commit' => classify(function (): array {
            DB::commit();

            return ['transaction_level' => DB::transactionLevel()];
        }),
        'rollback' => classify(function (): array {
            DB::rollBack();

            return ['transaction_level' => DB::transactionLevel()];
        }),
        'assign' => classify(fn (): array => assignmentResult($assignments->assign((string) $a['company_id'], (string) $a['employee_id'], (array) $a['input']))),
        'void' => classify(fn (): array => assignmentResult($assignments->void((string) $a['company_id'], (string) $a['assignment_id'], (array) $a['input']))),
        'reactivate' => classify(fn (): array => assignmentResult($assignments->reactivate((string) $a['company_id'], (string) $a['employee_id'], (array) $a['input']))),
        'deactivate_head' => classify(fn (): array => ['head_id' => $structure->deactivateHead((string) $a['company_id'], (string) $a['head_id'], 'Synthetic concurrency deactivation')->id]),
        'deactivate_subcategory' => classify(fn (): array => ['subcategory_id' => $structure->deactivateSubcategory((string) $a['company_id'], (string) $a['subcategory_id'], 'Synthetic concurrency deactivation')->id]),
        'lock_employee' => classify(function () use ($a): array {
            requireOpenTransaction();
            DB::select('select id from employees where company_id = ? and id = ? for update', [$a['company_id'], $a['employee_id']]);

            return [];
        }),
        'lock_assignment' => classify(function () use ($a): array {
            requireOpenTransaction();
            DB::select('select id from employee_salary_assignments where company_id = ? and id = ? for update', [$a['company_id'], $a['assignment_id']]);

            return [];
        }),
        // C06b: the production lock-timeout helper around a plain conflicting lock, so the raw SQLSTATE is observable.
        'helper_timeout_lock' => classify(function () use ($a): array {
            DB::transaction(fn () => SalaryLockTimeout::within(fn () => DB::select('select id from employees where company_id = ? and id = ? for update', [$a['company_id'], $a['employee_id']])));

            return [];
        }),
        // C07: one extra line; committed only if the database accepts it (which would be a defect), otherwise rolled back.
        'insert_line' => classify(fn (): array => rawTransaction(function () use ($a): void {
            EmployeeSalaryAssignmentLine::query()->create([
                'company_id' => $a['company_id'], 'salary_assignment_id' => $a['assignment_id'], 'pay_component_id' => $a['head_id'], 'monthly_amount' => $a['amount'],
            ]);
        }, true)),
        // C07: a version-1 assignment built directly (no registry), committed so the deferred line check runs at COMMIT.
        'raw_assignment' => classify(fn (): array => rawTransaction(function () use ($a): void {
            $assignment = EmployeeSalaryAssignment::query()->create([
                'company_id' => $a['company_id'], 'employee_id' => $a['employee_id'], 'employment_episode_id' => $a['episode_id'], 'version' => 1,
                'previous_assignment_id' => null, 'effective_from' => '2026-01-01', 'currency' => EmployeeSalaryAssignment::CURRENCY_BDT,
                'source' => EmployeeSalaryAssignment::SOURCE_MANUAL, 'reason' => 'Synthetic incomplete construction', 'line_count' => (int) $a['line_count'],
                'created_by_user_id' => $a['user_id'],
            ]);
            foreach ((array) $a['lines'] as [$head, $amount]) {
                EmployeeSalaryAssignmentLine::query()->create(['company_id' => $a['company_id'], 'salary_assignment_id' => $assignment->id, 'pay_component_id' => $head, 'monthly_amount' => $amount]);
            }
        }, true)),
        // C07: attempted edits of committed history; never committed.
        'mutate_history' => classify(fn (): array => rawTransaction(function () use ($a): void {
            match ((string) $a['kind']) {
                'update_line' => DB::update('update employee_salary_assignment_lines set monthly_amount = monthly_amount + 1 where company_id = ? and id = ?', [$a['company_id'], $a['id']]),
                'delete_line' => DB::delete('delete from employee_salary_assignment_lines where company_id = ? and id = ?', [$a['company_id'], $a['id']]),
                'update_reason' => DB::update("update employee_salary_assignments set reason = 'Synthetic edit' where company_id = ? and id = ?", [$a['company_id'], $a['id']]),
            };
        }, false)),
        // C08: a valid row whose foreign key needs KEY SHARE on the employee: an earlier, separated employment episode.
        'insert_episode' => classify(fn (): array => ['episode_id' => EmploymentEpisode::query()->create([
            'company_id' => $a['company_id'], 'employee_id' => $a['employee_id'], 'joining_date' => '2025-01-01', 'last_working_date' => '2025-06-30', 'episode_status' => 'separated',
        ])->id]),
        // C08 contrast: an ordinary non-key update of the employee row.
        'update_employee_name' => classify(fn (): array => ['rows' => DB::update('update employees set display_name = ? where company_id = ? and id = ?', ['Synthetic Concurrency C08 renamed', $a['company_id'], $a['employee_id']])]),
        'exit' => ['outcome' => 'ok'],
        default => ['outcome' => 'refused', 'reason' => 'unknown operation'],
    };
}

while (($line = fgets(STDIN)) !== false) {
    $command = json_decode(trim($line), true);
    if (! is_array($command)) {
        continue;
    }
    $started = hrtime(true);
    $result = run((string) ($command['op'] ?? ''), (array) ($command['args'] ?? []));
    emit(['seq' => $command['seq'] ?? null, 'worker' => $workerId, 'scenario' => $command['scenario'] ?? null, 'op' => $command['op'] ?? null]
        + $result + ['elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6)]);
    if (($command['op'] ?? '') === 'exit') {
        break;
    }
}

// Coordinator gone or exit requested: never leave a transaction open.
while (DB::transactionLevel() > 0) {
    DB::rollBack();
}
DB::disconnect();
