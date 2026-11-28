<?php

/**
 * PAY-M1a-C2: coordinator for the two-session salary concurrency harness.
 *
 * Usage (see README.md):
 *   php tools/concurrency/salary-concurrency.php --confirm=proedge_new_hrms_concurrency [--check-only] [--scenarios=C03A,C03B,...]
 *
 * Every mutation sends expected_latest_version and expected_latest_state explicitly (D-C03B).
 *
 * - Refuses unless the environment, the Laravel configuration and the live server
 *   all identify proedge_new_hrms_concurrency on 127.0.0.1:5432.
 * - Its own connection ("observer") is read-only and is used only to watch locks
 *   (pg_stat_activity / pg_locks / pg_blocking_pids) and to check integrity.
 * - Two workers (salary-worker.php A and B) are separate processes with separate
 *   PostgreSQL sessions; all writes happen in the workers.
 * - Synchronization is by observed lock state: B's request is sent, the observer
 *   waits (bounded) until B is blocked by A, and only then is A told to finish.
 * - Every wait is bounded. Any unexpected outcome stops the remaining scenarios,
 *   rolls back open transactions and stops the workers. Nothing is retried.
 * - Output is JSON lines with outcome classes, approved messages, SQLSTATEs,
 *   synthetic IDs and timings only. Salary amounts are never printed.
 * - It never deletes data; committed synthetic records remain for review. When
 *   salary rows already exist, --scenarios is required, and each run uses a fresh
 *   synthetic company, employees and codes.
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

const TARGET_DATABASE = 'proedge_new_hrms_concurrency';
const BLOCK_WAIT_SECONDS = 3.0;
const CALL_TIMEOUT_SECONDS = 20.0;

function out(array $event): void
{
    fwrite(STDOUT, json_encode($event, JSON_UNESCAPED_SLASHES)."\n");
    fflush(STDOUT);
}

final class StopRun extends RuntimeException {}

/** Scenario => the synthetic employees it needs (fresh ones are created for every run). */
const SCENARIO_EMPLOYEES = [
    'C01' => ['C01'], 'C02' => ['C02'], 'C03A' => ['C03A'], 'C03B' => ['C03B'], 'C03R' => ['C03R'], 'C04' => ['C04'],
    'C05A' => ['C05A'], 'C05B' => ['C05B'], 'C05C' => ['C05C'], 'C05D' => ['C05D'], 'C05E' => ['C05E'],
    'C06' => ['C06'], 'C07' => ['C07', 'C07C', 'C07D'], 'C08' => ['C08'],
];

$options = getopt('', ['confirm:', 'check-only', 'scenarios:']);
if (($options['confirm'] ?? null) !== TARGET_DATABASE) {
    out(['event' => 'refused', 'reason' => 'pass --confirm='.TARGET_DATABASE]);
    exit(2);
}
$checkOnly = array_key_exists('check-only', $options);
// PAY-M1a-C2-F1: --scenarios=C03A,C03B,... runs only those scenarios (C07 covers C07A-C07E); omitted means all.
$explicitSelection = isset($options['scenarios']);
$selectedScenarios = $explicitSelection ? array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $options['scenarios']))))) : array_keys(SCENARIO_EMPLOYEES);
$unknownScenarios = array_diff($selectedScenarios, array_keys(SCENARIO_EMPLOYEES));
if ($selectedScenarios === [] || $unknownScenarios !== []) {
    out(['event' => 'refused', 'reason' => 'unknown or empty --scenarios', 'unknown' => array_values($unknownScenarios)]);
    exit(2);
}

function selected(string $scenario): bool
{
    return in_array($scenario, $GLOBALS['selectedScenarios'], true);
}

$environment = [
    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '5432', 'DB_DATABASE' => TARGET_DATABASE, 'DB_URL' => '',
];
foreach ($environment as $key => $value) {
    if ((string) getenv($key) !== $value) {
        out(['event' => 'refused', 'reason' => 'environment '.$key]);
        exit(3);
    }
}
if (getenv('HRMS_TEST_DATABASE_ONLY') !== false || getenv('HRMS_DEVICE_LOG_FIXTURE') !== false) {
    out(['event' => 'refused', 'reason' => 'HRMS_TEST_DATABASE_ONLY / HRMS_DEVICE_LOG_FIXTURE must be unset']);
    exit(3);
}

$base = dirname(__DIR__, 2);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'database.default' => 'observer',
    'database.connections.observer' => array_merge(config('database.connections.pgsql'), [
        'url' => null, 'host' => '127.0.0.1', 'port' => '5432', 'database' => TARGET_DATABASE, 'application_name' => 'next-hrms-salary-conc-observer',
    ]),
    'logging.default' => 'null',
]);

function obs(): Connection
{
    return DB::connection('observer');
}

$live = obs()->selectOne('select current_database() d, inet_server_addr()::text a, inet_server_port() p, pg_backend_pid() pid, current_user u, (select rolsuper from pg_roles where rolname = current_user) su');
if ($live->d !== TARGET_DATABASE || config('database.connections.observer.database') !== TARGET_DATABASE || ! str_starts_with((string) $live->a, '127.0.0.1') || (int) $live->p !== 5432) {
    out(['event' => 'refused', 'reason' => 'observer database identity']);
    exit(4);
}
obs()->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
out(['event' => 'observer', 'database' => $live->d, 'address' => $live->a, 'port' => (int) $live->p, 'pid' => (int) $live->pid, 'role' => $live->u, 'superuser' => (bool) $live->su]);

const R_CHECKS = [
    'R1' => 'SELECT a.id FROM employee_salary_assignments a LEFT JOIN employee_salary_assignment_lines l ON l.company_id = a.company_id AND l.salary_assignment_id = a.id GROUP BY a.id, a.line_count HAVING count(l.id) <> a.line_count',
    'R2' => "SELECT a.id FROM employee_salary_assignments a WHERE NOT EXISTS (SELECT 1 FROM employee_salary_assignment_lines l JOIN pay_components c ON c.company_id = l.company_id AND c.id = l.pay_component_id WHERE l.company_id = a.company_id AND l.salary_assignment_id = a.id AND c.kind = 'earning')",
    'R3' => "SELECT x.id, y.id FROM employee_salary_assignments x JOIN employee_salary_assignments y ON y.company_id = x.company_id AND y.employee_id = x.employee_id AND y.id > x.id AND x.voided_at IS NULL AND y.voided_at IS NULL AND daterange(x.effective_from, x.effective_to, '[)') && daterange(y.effective_from, y.effective_to, '[)')",
    'R4' => 'SELECT employee_id FROM employee_salary_assignments GROUP BY company_id, employee_id HAVING max(version) <> count(*)',
    'R5' => 'SELECT company_id, employee_id FROM employee_salary_assignments WHERE effective_to IS NULL AND voided_at IS NULL GROUP BY company_id, employee_id HAVING count(*) > 1',
    'R6' => 'SELECT a.id FROM employee_salary_assignments a JOIN employee_salary_assignments p ON p.company_id = a.company_id AND p.id = a.previous_assignment_id WHERE p.employee_id <> a.employee_id OR p.employment_episode_id <> a.employment_episode_id OR p.version >= a.version',
    'R7' => 'SELECT id FROM employee_salary_assignments WHERE (effective_to IS NULL) <> (closed_at IS NULL) OR (closed_at IS NULL) <> (closed_by_user_id IS NULL) OR (voided_at IS NULL) <> (voided_by_user_id IS NULL) OR (voided_at IS NULL) <> (void_reason IS NULL)',
    'R8' => 'SELECT a.id FROM employee_salary_assignments a JOIN employment_episodes e ON e.company_id = a.company_id AND e.employee_id = a.employee_id AND e.id = a.employment_episode_id WHERE a.effective_from < e.joining_date OR (e.last_working_date IS NOT NULL AND a.effective_from > e.last_working_date)',
    'R9' => "SELECT l.id FROM employee_salary_assignment_lines l JOIN pay_components c ON c.id = l.pay_component_id WHERE c.company_id <> l.company_id OR (c.kind = 'deduction' AND c.calculation <> 'fixed_monthly')",
];

function rChecks(): array
{
    $result = [];
    foreach (R_CHECKS as $name => $sql) {
        $result[$name] = count(obs()->select($sql));
    }

    return $result;
}

function schemaState(): array
{
    return [
        'migrations' => (int) obs()->table('migrations')->count(),
        'salary_triggers_enabled' => (int) obs()->selectOne("select count(*) n from pg_trigger where not tgisinternal and tgenabled = 'O' and tgrelid in ('pay_component_subcategories'::regclass,'pay_components'::regclass,'employee_salary_assignments'::regclass,'employee_salary_assignment_lines'::regclass)")->n,
        'deferred_line_check' => obs()->selectOne("select tgdeferrable d, tginitdeferred i from pg_trigger where tgname = 'employee_salary_assignments_has_earning'"),
        'no_overlap_exclusion' => (int) obs()->selectOne("select count(*) n from pg_constraint where conname = 'employee_salary_assignments_no_overlap' and contype = 'x'")->n,
        'function_hash' => obs()->selectOne("select md5(string_agg(pg_get_functiondef(p.oid), '' ORDER BY proname)) h from pg_proc p where proname in ('pay_components_guard','employee_salary_assignments_guard','employee_salary_assignment_lines_guard','check_salary_assignment_lines')")->h,
    ];
}

function salaryCounts(): array
{
    $counts = [];
    foreach (['pay_component_subcategories', 'pay_components', 'employee_salary_assignments', 'employee_salary_assignment_lines', 'audit_events'] as $table) {
        $counts[$table] = (int) obs()->table($table)->count();
    }

    return $counts;
}

/**
 * Version history of one synthetic employee, without amounts.
 */
function history(string $employeeId): array
{
    return array_map(fn ($r) => (array) $r, obs()->select(
        "select a.id, a.version, p.version previous_version, a.effective_from::text effective_from, a.effective_to::text effective_to, a.voided_at is not null voided, a.line_count,
                (select count(*) from employee_salary_assignment_lines l where l.company_id = a.company_id and l.salary_assignment_id = a.id) lines,
                (select count(*) from employee_salary_assignment_lines l join pay_components c on c.company_id = l.company_id and c.id = l.pay_component_id where l.company_id = a.company_id and l.salary_assignment_id = a.id and c.kind = 'earning') earning_lines
         from employee_salary_assignments a left join employee_salary_assignments p on p.company_id = a.company_id and p.id = a.previous_assignment_id
         where a.employee_id = ? order by a.version",
        [$employeeId],
    ));
}

function auditCount(string $companyId): int
{
    return (int) obs()->table('audit_events')->where('company_id', $companyId)->count();
}

final class Worker
{
    public int $pid = 0;

    private Process $process;

    private InputStream $input;

    private string $buffer = '';

    private int $seq = 0;

    /** @var array<int, array<string, mixed>> */
    private array $responses = [];

    public function __construct(public string $id, string $script, array $environment, string $cwd)
    {
        $this->input = new InputStream;
        $this->process = new Process([PHP_BINARY, $script, $id], $cwd, $environment, null, 600);
        $this->process->setInput($this->input);
        $this->process->start();
        $hello = $this->await(0, CALL_TIMEOUT_SECONDS);
        if (($hello['outcome'] ?? null) !== 'ok' || ($hello['database'] ?? null) !== TARGET_DATABASE) {
            throw new StopRun('worker '.$id.' did not verify its database identity');
        }
        $this->pid = (int) $hello['pid'];
        out(['event' => 'worker', 'worker' => $id] + $hello);
    }

    public function send(string $scenario, string $op, array $args = []): int
    {
        $seq = ++$this->seq;
        $this->input->write(json_encode(['seq' => $seq, 'scenario' => $scenario, 'op' => $op, 'args' => $args], JSON_UNESCAPED_SLASHES)."\n");
        $this->pump();

        return $seq;
    }

    public function pump(): void
    {
        $this->buffer .= $this->process->getIncrementalOutput();
        $this->process->getIncrementalErrorOutput(); // discarded: never printed
        while (($at = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $at);
            $this->buffer = substr($this->buffer, $at + 1);
            $data = json_decode($line, true);
            if (is_array($data) && isset($data['seq'])) {
                $this->responses[(int) $data['seq']] = $data;
            }
        }
    }

    public function has(int $seq): bool
    {
        $this->pump();

        return isset($this->responses[$seq]);
    }

    public function await(int $seq, float $timeout): ?array
    {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            $this->pump();
            if (isset($this->responses[$seq])) {
                return $this->responses[$seq];
            }
            if (! $this->process->isRunning()) {
                $this->pump();

                return $this->responses[$seq] ?? null;
            }
            usleep(20000);
        }

        return null;
    }

    public function call(string $scenario, string $op, array $args = [], float $timeout = CALL_TIMEOUT_SECONDS): array
    {
        $result = $this->await($this->send($scenario, $op, $args), $timeout);
        if ($result === null) {
            throw new StopRun($this->id.' '.$op.' did not answer within '.$timeout.'s');
        }

        return $result;
    }

    public function stop(): void
    {
        if ($this->process->isRunning()) {
            $this->input->write(json_encode(['seq' => ++$this->seq, 'op' => 'exit'])."\n");
            $this->await($this->seq, 5.0);
            $this->input->close();
            $this->process->stop(5);
        }
    }

    public function running(): bool
    {
        return $this->process->isRunning();
    }
}

/**
 * Waits (bounded) until $blocked is waiting on a lock held by $holder. Returns the observation, or null.
 */
function waitBlocked(Worker $blocked, int $seq, Worker $holder): ?array
{
    $start = microtime(true);
    while (microtime(true) - $start < BLOCK_WAIT_SECONDS) {
        if ($blocked->has($seq)) {
            return null;
        }
        $row = obs()->selectOne('select wait_event_type, wait_event, pg_blocking_pids(pid)::text blockers from pg_stat_activity where pid = ?', [$blocked->pid]);
        $blockers = $row === null ? [] : array_map('intval', array_filter(explode(',', trim((string) $row->blockers, '{}'))));
        if (in_array($holder->pid, $blockers, true)) {
            $locks = array_map(fn ($l) => $l->locktype.':'.$l->mode.($l->rel !== '' ? ':'.$l->rel : ''), obs()->select("select locktype, mode, coalesce(relation::regclass::text, '') rel from pg_locks where pid = ? and not granted", [$blocked->pid]));

            return ['blocked_by' => $holder->id, 'wait_event' => $row->wait_event_type.'/'.$row->wait_event, 'waiting_locks' => $locks, 'observed_after_ms' => (int) round((microtime(true) - $start) * 1000)];
        }
        usleep(50000);
    }

    return null;
}

/**
 * Bounded check that $worker finished $seq while never being blocked by $holder.
 */
function completedWithoutBlocking(Worker $worker, int $seq, Worker $holder, float $timeout = 5.0): array
{
    $start = microtime(true);
    $everBlocked = false;
    while (microtime(true) - $start < $timeout) {
        if ($worker->has($seq)) {
            return ['response' => $worker->await($seq, 0.1), 'ever_blocked_by_holder' => $everBlocked];
        }
        $row = obs()->selectOne('select pg_blocking_pids(pid)::text blockers from pg_stat_activity where pid = ?', [$worker->pid]);
        $blockers = $row === null ? [] : array_map('intval', array_filter(explode(',', trim((string) $row->blockers, '{}'))));
        $everBlocked = $everBlocked || in_array($holder->pid, $blockers, true);
        usleep(50000);
    }

    return ['response' => null, 'ever_blocked_by_holder' => $everBlocked];
}

$results = [];
$stopped = null;

/**
 * Records an expectation; an unexpected result stops the run.
 */
function expect(string $scenario, string $label, bool $ok, array $detail = []): void
{
    global $results;
    $results[] = ['scenario' => $scenario, 'check' => $label, 'pass' => $ok] + $detail;
    out(['event' => 'check', 'scenario' => $scenario, 'check' => $label, 'pass' => $ok] + $detail);
    if (! $ok) {
        throw new StopRun($scenario.': '.$label);
    }
}

function outcome(?array $r): string
{
    return (string) ($r['outcome'] ?? 'none');
}

function safeResult(?array $r): array
{
    return array_intersect_key($r ?? [], array_flip(['outcome', 'status', 'message', 'fields', 'messages', 'sqlstate', 'stage', 'class', 'assignment_id', 'version', 'elapsed_ms', 'lock_timeout', 'transaction_level']));
}

/**
 * The standard contended interleaving: A runs $aOp inside an open transaction, B sends $bOp, the observer
 * confirms B is blocked by A, then A finishes ($aEnd) and B's result is collected.
 */
function contend(string $scenario, Worker $a, Worker $b, string $aOp, array $aArgs, string $bOp, array $bArgs, string $aEnd = 'commit'): array
{
    expect($scenario, 'A begin', outcome($a->call($scenario, 'begin')) === 'ok');
    $aResult = $a->call($scenario, $aOp, $aArgs);
    out(['event' => 'step', 'scenario' => $scenario, 'worker' => 'A', 'op' => $aOp] + safeResult($aResult));
    $seq = $b->send($scenario, $bOp, $bArgs);
    $sent = microtime(true);
    $blocked = waitBlocked($b, $seq, $a);
    out(['event' => 'lock', 'scenario' => $scenario, 'observed' => $blocked]);
    $aFinish = $a->call($scenario, $aEnd);
    $bResult = $b->await($seq, CALL_TIMEOUT_SECONDS);
    $bWaitMs = (int) round((microtime(true) - $sent) * 1000);
    out(['event' => 'step', 'scenario' => $scenario, 'worker' => 'B', 'op' => $bOp, 'b_total_ms' => $bWaitMs] + safeResult($bResult));

    return ['a' => $aResult, 'a_finish' => $aFinish, 'b' => $bResult, 'blocked' => $blocked];
}

function input(array $f, string $employee, string $from, ?int $expected, ?string $state, array $lines, string $reason = 'Synthetic concurrency change'): array
{
    return [
        'company_id' => $f['company_id'], 'employee_id' => $f['employees'][$employee]['employee_id'],
        'input' => [
            'employment_episode_id' => $f['employees'][$employee]['episode_id'], 'effective_from_inclusive' => $from, 'reason' => $reason,
            'expected_latest_version' => $expected, 'expected_latest_state' => $state,
            'lines' => array_map(fn (array $line): array => ['pay_component_id' => $f['heads'][$line[0]], 'monthly_amount' => $line[1]], $lines),
        ],
    ];
}

function idleCheck(string $scenario, Worker ...$workers): void
{
    foreach ($workers as $worker) {
        $state = $worker->call($scenario, 'state');
        // The observer reads the worker's own session state: "idle" (not "idle in transaction") after the call.
        $session = obs()->selectOne('select state from pg_stat_activity where pid = ?', [$worker->pid]);
        $pgState = $session?->state;
        expect($scenario, $worker->id.' has no open transaction', outcome($state) === 'ok' && $state['transaction_level'] === 0 && $state['lock_timeout'] === '0' && $pgState === 'idle', safeResult($state) + ['pg_state' => $pgState]);
    }
}

function integrity(string $scenario, array $f, array $employees, int $auditBefore, int $expectedAuditDelta): void
{
    $r = rChecks();
    expect($scenario, 'R1-R9 zero', array_sum($r) === 0, ['R' => $r]);
    foreach ($employees as $key) {
        $versions = history($f['employees'][$key]['employee_id']);
        $ok = true;
        foreach ($versions as $v) {
            $ok = $ok && (int) $v['lines'] === (int) $v['line_count'] && (int) $v['earning_lines'] >= 1;
        }
        expect($scenario, $key.' line counts and earning lines', $ok, ['history' => array_map(fn ($v) => array_diff_key($v, ['id' => 1]), $versions)]);
    }
    $delta = auditCount($f['company_id']) - $auditBefore;
    expect($scenario, 'audit delta '.$expectedAuditDelta, $delta === $expectedAuditDelta, ['audit_delta' => $delta]);
}

// ---------------------------------------------------------------------------------------------
$workerEnvironment = $environment + ['HRMS_TEST_DATABASE_ONLY' => false, 'HRMS_DEVICE_LOG_FIXTURE' => false];
$script = __DIR__.'/salary-worker.php';
$a = $b = null;

try {
    $schema = schemaState();
    out(['event' => 'schema_before', 'schema' => $schema, 'counts' => salaryCounts(), 'R' => rChecks()]);
    if ($schema['migrations'] !== 34 || $schema['salary_triggers_enabled'] !== 9 || $schema['no_overlap_exclusion'] !== 1) {
        throw new StopRun('schema baseline differs');
    }

    $a = new Worker('A', $script, $workerEnvironment, $base);
    $b = new Worker('B', $script, $workerEnvironment, $base);
    if ($a->pid === $b->pid || $a->pid === (int) $live->pid || $b->pid === (int) $live->pid) {
        throw new StopRun('backend process IDs are not distinct');
    }
    out(['event' => 'sessions', 'observer_pid' => (int) $live->pid, 'a_pid' => $a->pid, 'b_pid' => $b->pid]);

    if ($checkOnly) {
        idleCheck('CHECK', $a, $b);
        out(['event' => 'check_only_complete']);
    } else {
        $counts = salaryCounts();
        // Existing synthetic records from earlier runs are kept. A further run must name its scenarios explicitly;
        // it gets a fresh company, fresh employees and fresh codes, and never touches earlier records.
        if (! $explicitSelection && $counts['pay_component_subcategories'] + $counts['pay_components'] + $counts['employee_salary_assignments'] + $counts['employee_salary_assignment_lines'] !== 0) {
            throw new StopRun('salary records already exist: name the scenarios to run with --scenarios');
        }
        out(['event' => 'selection', 'scenarios' => $selectedScenarios, 'existing_counts' => $counts]);

        // Fixtures (worker A, one committed transaction, real structure registry for subcategories and heads).
        $tag = 'R'.strtoupper(substr(base_convert((string) time(), 10, 36), -5));
        $employeeKeys = array_values(array_unique(array_merge(...array_map(fn (string $s): array => SCENARIO_EMPLOYEES[$s], $selectedScenarios))));
        $fixture = $a->call('FIXTURE', 'fixture', ['tag' => $tag, 'employees' => $employeeKeys]);
        expect('FIXTURE', 'synthetic fixtures created', outcome($fixture) === 'ok');
        $f = $fixture['fixtures'];
        expect('FIXTURE', 'B actor', outcome($b->call('FIXTURE', 'actor', ['user_id' => $f['user_id']])) === 'ok');
        out(['event' => 'fixtures', 'tag' => $tag, 'company_id' => $f['company_id'], 'subcategories' => count($f['subcategories']), 'heads' => count($f['heads']), 'employees' => count($f['employees']), 'counts' => salaryCounts()]);
        $co = ['company_id' => $f['company_id']];
        $stale = 'The salary assignment changed since it was loaded. Reload and try again.';
        $timeoutConflict = 'The salary structure changed at the same time. Reload and try again.';
        $inactive = 'is inactive or under an inactive subcategory and cannot be newly used';

        if (selected('C01')) {
            // C01: concurrent initial assignment.
            $audit = auditCount($f['company_id']);
            $c = contend('C01', $a, $b, 'assign', input($f, 'C01', '2026-01-01', null, null, [['BASIC', '1000.00']]), 'assign', input($f, 'C01', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            expect('C01', 'A assigned v1', outcome($c['a']) === 'ok' && $c['a']['version'] === 1);
            expect('C01', 'B blocked by A on the employee lock', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C01', 'A committed', outcome($c['a_finish']) === 'ok');
            expect('C01', 'B sanitized 409', outcome($c['b']) === 'conflict' && $c['b']['message'] === $stale);
            expect('C01', 'exactly one version', count(history($f['employees']['C01']['employee_id'])) === 1);
            idleCheck('C01', $a, $b);
            integrity('C01', $f, ['C01'], $audit, 1);

        }

        if (selected('C02')) {
            // C02: concurrent revision with the same expected version.
            $audit = auditCount($f['company_id']);
            expect('C02', 'setup v1', outcome($a->call('C02', 'assign', input($f, 'C02', '2026-01-01', null, null, [['BASIC', '1000.00']]))) === 'ok');
            $c = contend('C02', $a, $b, 'assign', input($f, 'C02', '2026-03-01', 1, 'current', [['BASIC', '1100.00']]), 'assign', input($f, 'C02', '2026-04-01', 1, 'current', [['BASIC', '1200.00']]));
            expect('C02', 'A revised to v2', outcome($c['a']) === 'ok' && $c['a']['version'] === 2);
            expect('C02', 'B blocked by A', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C02', 'B sanitized 409', outcome($c['b']) === 'conflict' && $c['b']['message'] === $stale);
            $h = history($f['employees']['C02']['employee_id']);
            expect('C02', 'v1 closed at v2 start and v2 links to v1', count($h) === 2 && $h[0]['effective_to'] === '2026-03-01' && (int) $h[1]['previous_version'] === 1 && $h[1]['effective_to'] === null);
            idleCheck('C02', $a, $b);
            integrity('C02', $f, ['C02'], $audit, 3);

        }

        if (selected('C03A')) {
            // C03 order 1: revision holds, void waits.
            $audit = auditCount($f['company_id']);
            $v1 = $a->call('C03A', 'assign', input($f, 'C03A', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            expect('C03A', 'setup v1', outcome($v1) === 'ok');
            $c = contend('C03A', $a, $b, 'assign', input($f, 'C03A', '2026-03-01', 1, 'current', [['BASIC', '1100.00']]), 'void', $co + ['assignment_id' => $v1['assignment_id'], 'input' => ['reason' => 'Synthetic void', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']]);
            expect('C03A', 'A revised to v2', outcome($c['a']) === 'ok' && $c['a']['version'] === 2);
            expect('C03A', 'B blocked by A', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C03A', 'B void refused as stale (409)', outcome($c['b']) === 'conflict' && $c['b']['message'] === $stale);
            $h = history($f['employees']['C03A']['employee_id']);
            expect('C03A', 'v1 closed (not voided), v2 current', count($h) === 2 && ! $h[0]['voided'] && $h[0]['effective_to'] === '2026-03-01' && $h[1]['effective_to'] === null);
            idleCheck('C03A', $a, $b);
            integrity('C03A', $f, ['C03A'], $audit, 3);

        }

        if (selected('C03B')) {
            // C03 order 2 (D-C03B): A voids v1 while B's revision, prepared against v1 (version 1, state current),
            // waits. A void does not change the version number; the expected state now detects it: B gets 409.
            $audit = auditCount($f['company_id']);
            $v1 = $a->call('C03B', 'assign', input($f, 'C03B', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            expect('C03B', 'setup v1', outcome($v1) === 'ok');
            $c = contend('C03B', $a, $b, 'void', $co + ['assignment_id' => $v1['assignment_id'], 'input' => ['reason' => 'Synthetic void', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']], 'assign', input($f, 'C03B', '2026-03-01', 1, 'current', [['BASIC', '1100.00']]));
            expect('C03B', 'A voided v1', outcome($c['a']) === 'ok' && $c['a']['version'] === 1);
            expect('C03B', 'B blocked by A', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C03B', 'A committed the void', outcome($c['a_finish']) === 'ok');
            expect('C03B', 'B stale-state revision refused with sanitized 409', outcome($c['b']) === 'conflict' && $c['b']['message'] === $stale, ['b' => safeResult($c['b'])]);
            $h = history($f['employees']['C03B']['employee_id']);
            expect('C03B', 'v1 voided and unchanged; no v2 from the stale request', count($h) === 1 && $h[0]['voided'] && $h[0]['effective_to'] === null);
            idleCheck('C03B', $a, $b);
            integrity('C03B', $f, ['C03B'], $audit, 2);
        }

        if (selected('C03R')) {
            // C03R (single session, not concurrency evidence): after a void, the stale expectation is refused and a
            // deliberately refreshed replacement (version 1, state voided) is still permitted.
            $audit = auditCount($f['company_id']);
            $v1 = $b->call('C03R', 'assign', input($f, 'C03R', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            $void = $b->call('C03R', 'void', $co + ['assignment_id' => $v1['assignment_id'] ?? '', 'input' => ['reason' => 'Synthetic void', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']]);
            expect('C03R', 'setup v1 and void v1', outcome($v1) === 'ok' && outcome($void) === 'ok');
            $staleRevision = $b->call('C03R', 'assign', input($f, 'C03R', '2026-03-01', 1, 'current', [['BASIC', '1100.00']]));
            expect('C03R', 'stale state refused with sanitized 409', outcome($staleRevision) === 'conflict' && $staleRevision['message'] === $stale, ['b' => safeResult($staleRevision)]);
            $replacement = $b->call('C03R', 'assign', input($f, 'C03R', '2026-03-01', 1, 'voided', [['BASIC', '1100.00']]));
            expect('C03R', 'refreshed replacement permitted (v2, no predecessor)', outcome($replacement) === 'ok' && $replacement['version'] === 2, ['b' => safeResult($replacement)]);
            $h = history($f['employees']['C03R']['employee_id']);
            expect('C03R', 'v1 voided and unchanged; v2 current with no predecessor', count($h) === 2 && $h[0]['voided'] && $h[0]['effective_to'] === null && $h[1]['previous_version'] === null && $h[1]['effective_to'] === null);
            idleCheck('C03R', $a, $b);
            integrity('C03R', $f, ['C03R'], $audit, 3);

        }

        if (selected('C04')) {
            // C04: concurrent reactivation of the same voided latest version.
            $audit = auditCount($f['company_id']);
            $v1 = $a->call('C04', 'assign', input($f, 'C04', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            $v2 = $a->call('C04', 'assign', input($f, 'C04', '2026-03-01', 1, 'current', [['BASIC', '1100.00']]));
            $void = $a->call('C04', 'void', $co + ['assignment_id' => $v2['assignment_id'] ?? '', 'input' => ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']]);
            expect('C04', 'setup v1, v2 and void v2', outcome($v1) === 'ok' && outcome($v2) === 'ok' && outcome($void) === 'ok');
            $restore = ['company_id' => $f['company_id'], 'employee_id' => $f['employees']['C04']['employee_id'], 'input' => [
                'restore_from_assignment_id' => $v1['assignment_id'], 'effective_from_inclusive' => '2026-03-01', 'reason' => 'Synthetic restoration', 'expected_latest_version' => 2,
                'expected_latest_state' => 'voided',
                'lines' => [['pay_component_id' => $f['heads']['BASIC'], 'monthly_amount' => '1000.00']],
            ]];
            $c = contend('C04', $a, $b, 'reactivate', $restore, 'reactivate', $restore);
            expect('C04', 'A restored v1 as v3', outcome($c['a']) === 'ok' && $c['a']['version'] === 3);
            expect('C04', 'B blocked by A', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C04', 'B sanitized 409', outcome($c['b']) === 'conflict' && $c['b']['message'] === $stale);
            $h = history($f['employees']['C04']['employee_id']);
            expect('C04', 'v1 closed, v2 voided, exactly one v3 linked to v1', count($h) === 3 && $h[0]['effective_to'] === '2026-03-01' && ! $h[0]['voided'] && $h[1]['voided'] && (int) $h[2]['previous_version'] === 1 && $h[2]['effective_to'] === null);
            idleCheck('C04', $a, $b);
            integrity('C04', $f, ['C04'], $audit, 5);

        }

        if (selected('C05A')) {
            // C05a: head deactivation first, then an assignment that adds the head.
            $audit = auditCount($f['company_id']);
            $c = contend('C05A', $a, $b, 'deactivate_head', $co + ['head_id' => $f['heads']['H5A']], 'assign', input($f, 'C05A', '2026-01-01', null, null, [['BASIC', '1000.00'], ['H5A', '100.00']]));
            expect('C05A', 'A deactivated head', outcome($c['a']) === 'ok');
            expect('C05A', 'B blocked by A on the head', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C05A', 'B refused: head inactive (422)', outcome($c['b']) === 'validation' && str_contains(implode(' ', $c['b']['messages']), $inactive));
            expect('C05A', 'no version', count(history($f['employees']['C05A']['employee_id'])) === 0);
            idleCheck('C05A', $a, $b);
            integrity('C05A', $f, ['C05A'], $audit, 1);

        }

        if (selected('C05B')) {
            // C05b: assignment first, then head deactivation.
            $audit = auditCount($f['company_id']);
            $c = contend('C05B', $a, $b, 'assign', input($f, 'C05B', '2026-01-01', null, null, [['BASIC', '1000.00'], ['H5B', '100.00']]), 'deactivate_head', $co + ['head_id' => $f['heads']['H5B']]);
            expect('C05B', 'A assigned with the head', outcome($c['a']) === 'ok');
            expect('C05B', 'B blocked by A on the head', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C05B', 'B deactivated after A committed', outcome($c['b']) === 'ok');
            idleCheck('C05B', $a, $b);
            integrity('C05B', $f, ['C05B'], $audit, 2);

        }

        if (selected('C05C')) {
            // C05c: subcategory deactivation first, then an assignment with a head under it.
            $audit = auditCount($f['company_id']);
            $c = contend('C05C', $a, $b, 'deactivate_subcategory', $co + ['subcategory_id' => $f['subcategories']['S5C']], 'assign', input($f, 'C05C', '2026-01-01', null, null, [['BASIC', '1000.00'], ['H5C', '100.00']]));
            expect('C05C', 'A deactivated subcategory', outcome($c['a']) === 'ok');
            expect('C05C', 'B blocked by A on the subcategory', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C05C', 'B refused: subcategory inactive (422)', outcome($c['b']) === 'validation' && str_contains(implode(' ', $c['b']['messages']), $inactive));
            expect('C05C', 'no version', count(history($f['employees']['C05C']['employee_id'])) === 0);
            idleCheck('C05C', $a, $b);
            integrity('C05C', $f, ['C05C'], $audit, 1);

        }

        if (selected('C05D')) {
            // C05d: assignment first, then subcategory deactivation.
            $audit = auditCount($f['company_id']);
            $c = contend('C05D', $a, $b, 'assign', input($f, 'C05D', '2026-01-01', null, null, [['BASIC', '1000.00'], ['H5D', '100.00']]), 'deactivate_subcategory', $co + ['subcategory_id' => $f['subcategories']['S5D']]);
            expect('C05D', 'A assigned with the head', outcome($c['a']) === 'ok');
            expect('C05D', 'B blocked by A on the subcategory', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C05D', 'B deactivated after A committed', outcome($c['b']) === 'ok');
            idleCheck('C05D', $a, $b);
            integrity('C05D', $f, ['C05D'], $audit, 2);

        }

        if (selected('C05E')) {
            // C05e: deactivation first, then an unchanged carry-forward (allowed); then a changed amount (refused, single session).
            $audit = auditCount($f['company_id']);
            expect('C05E', 'setup v1 with the head', outcome($a->call('C05E', 'assign', input($f, 'C05E', '2026-01-01', null, null, [['BASIC', '1000.00'], ['H5E', '200.00']]))) === 'ok');
            $c = contend('C05E', $a, $b, 'deactivate_head', $co + ['head_id' => $f['heads']['H5E']], 'assign', input($f, 'C05E', '2026-03-01', 1, 'current', [['BASIC', '1100.00'], ['H5E', '200.00']]));
            expect('C05E', 'A deactivated head', outcome($c['a']) === 'ok');
            expect('C05E', 'B blocked by A on the head', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C05E', 'B unchanged carry-forward allowed (v2)', outcome($c['b']) === 'ok' && $c['b']['version'] === 2);
            $changed = $b->call('C05E', 'assign', input($f, 'C05E', '2026-05-01', 2, 'current', [['BASIC', '1100.00'], ['H5E', '250.00']]));
            expect('C05E', 'changed amount on inactive head refused (422, single session)', outcome($changed) === 'validation' && in_array('lines', $changed['fields'], true), ['b' => safeResult($changed)]);
            idleCheck('C05E', $a, $b);
            integrity('C05E', $f, ['C05E'], $audit, 4);

        }

        if (selected('C06')) {
            // C06: real five-second lock timeout behind a plain employee lock held by A.
            $audit = auditCount($f['company_id']);
            expect('C06', 'A begin', outcome($a->call('C06', 'begin')) === 'ok');
            expect('C06', 'A holds employee FOR UPDATE', outcome($a->call('C06', 'lock_employee', $co + ['employee_id' => $f['employees']['C06']['employee_id']])) === 'ok');
            $before = $b->call('C06', 'state');
            $seq = $b->send('C06', 'assign', input($f, 'C06', '2026-01-01', null, null, [['BASIC', '1000.00']]));
            $blocked = waitBlocked($b, $seq, $a);
            out(['event' => 'lock', 'scenario' => 'C06', 'observed' => $blocked]);
            $timed = $b->await($seq, 15.0);
            $after = $b->call('C06', 'state');
            expect('C06', 'B waited on A', $blocked !== null, ['observed' => $blocked]);
            expect('C06', 'registry timeout returned sanitized 409 after ~5s, once', outcome($timed) === 'conflict' && $timed['message'] === $timeoutConflict && $timed['elapsed_ms'] >= 4500 && $timed['elapsed_ms'] < 9000, ['b' => safeResult($timed)]);
            expect('C06', 'B lock_timeout restored and no transaction left', $before['lock_timeout'] === '0' && $after['lock_timeout'] === '0' && $after['transaction_level'] === 0, ['before' => safeResult($before), 'after' => safeResult($after)]);
            $seq = $b->send('C06', 'helper_timeout_lock', $co + ['employee_id' => $f['employees']['C06']['employee_id']]);
            $blocked = waitBlocked($b, $seq, $a);
            $raw = $b->await($seq, 15.0);
            expect('C06', 'production timeout helper raises SQLSTATE 55P03 after ~5s', $blocked !== null && outcome($raw) === 'db_error' && $raw['sqlstate'] === '55P03' && $raw['elapsed_ms'] >= 4500 && $raw['elapsed_ms'] < 9000, ['b' => safeResult($raw), 'observed' => $blocked]);
            expect('C06', 'A rolled back', outcome($a->call('C06', 'rollback')) === 'ok');
            expect('C06', 'no version written', count(history($f['employees']['C06']['employee_id'])) === 0);
            idleCheck('C06', $a, $b);
            integrity('C06', $f, ['C06'], $audit, 0);

        }

        if (selected('C07')) {
            // C07: salary-line integrity.
            $audit = auditCount($f['company_id']);
            $v1 = $a->call('C07', 'assign', input($f, 'C07', '2026-01-01', null, null, [['BASIC', '1000.00'], ['HOUSE', '200.00']]));
            expect('C07', 'setup v1 with 2 lines', outcome($v1) === 'ok');
            // C07a (concurrent): A holds the committed parent FOR UPDATE; B's extra line waits in the line guard, then is refused.
            $c = contend('C07A', $a, $b, 'lock_assignment', $co + ['assignment_id' => $v1['assignment_id']], 'insert_line', $co + ['assignment_id' => $v1['assignment_id'], 'head_id' => $f['heads']['H7'], 'amount' => '50.00'], 'rollback');
            expect('C07A', 'B blocked by A on the parent assignment', $c['blocked'] !== null, ['observed' => $c['blocked']]);
            expect('C07A', 'B extra line refused (P0001)', outcome($c['b']) === 'db_error' && $c['b']['sqlstate'] === 'P0001' && $c['b']['stage'] === 'statement', ['b' => safeResult($c['b'])]);
            // C07b (concurrent): B inserts a line into A's in-progress (uncommitted) v2; observe what PostgreSQL does.
            expect('C07B', 'A begin', outcome($a->call('C07B', 'begin')) === 'ok');
            $v2 = $a->call('C07B', 'assign', input($f, 'C07', '2026-03-01', 1, 'current', [['BASIC', '1100.00'], ['HOUSE', '200.00']]));
            expect('C07B', 'A built v2 (uncommitted)', outcome($v2) === 'ok' && $v2['version'] === 2);
            $seq = $b->send('C07B', 'insert_line', $co + ['assignment_id' => $v2['assignment_id'], 'head_id' => $f['heads']['H7'], 'amount' => '50.00']);
            $blocked = waitBlocked($b, $seq, $a);
            $early = $b->has($seq) ? $b->await($seq, 0.1) : null;
            out(['event' => 'lock', 'scenario' => 'C07B', 'observed' => $blocked, 'b_finished_before_a_commit' => $early !== null]);
            expect('C07B', 'A committed v2', outcome($a->call('C07B', 'commit')) === 'ok');
            $late = $early ?? $b->await($seq, CALL_TIMEOUT_SECONDS);
            expect('C07B', 'B line into the in-progress assignment did not commit', outcome($late) === 'db_error' && in_array($late['sqlstate'], ['23503', 'P0001'], true), ['b' => safeResult($late), 'blocked' => $blocked !== null]);
            // C07c-e (single-session constraint checks, not concurrency evidence).
            $short = $b->call('C07C', 'raw_assignment', $co + ['employee_id' => $f['employees']['C07C']['employee_id'], 'episode_id' => $f['employees']['C07C']['episode_id'], 'user_id' => $f['user_id'], 'line_count' => 2, 'lines' => [[$f['heads']['BASIC'], '1000.00']]]);
            expect('C07C', 'incomplete declared line set refused at COMMIT (23514)', outcome($short) === 'db_error' && $short['stage'] === 'commit' && $short['sqlstate'] === '23514', ['b' => safeResult($short)]);
            $noEarning = $b->call('C07D', 'raw_assignment', $co + ['employee_id' => $f['employees']['C07D']['employee_id'], 'episode_id' => $f['employees']['C07D']['episode_id'], 'user_id' => $f['user_id'], 'line_count' => 1, 'lines' => [[$f['heads']['FDED'], '100.00']]]);
            expect('C07D', 'no earning line refused at COMMIT (23514)', outcome($noEarning) === 'db_error' && $noEarning['stage'] === 'commit' && $noEarning['sqlstate'] === '23514', ['b' => safeResult($noEarning)]);
            $lineId = obs()->table('employee_salary_assignment_lines')->where('salary_assignment_id', $v1['assignment_id'])->orderBy('id')->value('id');
            foreach (['update_line' => $lineId, 'delete_line' => $lineId, 'update_reason' => $v1['assignment_id']] as $kind => $id) {
                $m = $b->call('C07E', 'mutate_history', $co + ['kind' => $kind, 'id' => $id]);
                expect('C07E', 'history '.$kind.' refused (P0001)', outcome($m) === 'db_error' && $m['sqlstate'] === 'P0001', ['b' => safeResult($m)]);
            }
            expect('C07', 'no rows for C07C/C07D', count(history($f['employees']['C07C']['employee_id'])) === 0 && count(history($f['employees']['C07D']['employee_id'])) === 0);
            idleCheck('C07', $a, $b);
            integrity('C07', $f, ['C07'], $audit, 3);

        }

        if (selected('C08')) {
            // C08: KEY SHARE foreign-key insert alongside the registry's FOR NO KEY UPDATE employee lock; contrast with a row update.
            $audit = auditCount($f['company_id']);
            expect('C08', 'A begin', outcome($a->call('C08', 'begin')) === 'ok');
            expect('C08', 'A assigned (employee FOR NO KEY UPDATE held)', outcome($a->call('C08', 'assign', input($f, 'C08', '2026-01-01', null, null, [['BASIC', '1000.00']]))) === 'ok');
            $seq = $b->send('C08', 'insert_episode', $co + ['employee_id' => $f['employees']['C08']['employee_id']]);
            $fk = completedWithoutBlocking($b, $seq, $a);
            expect('C08', 'B episode insert (FK KEY SHARE) completed while A held its lock, never blocked', outcome($fk['response']) === 'ok' && $fk['ever_blocked_by_holder'] === false, ['b' => safeResult($fk['response'])]);
            $seq = $b->send('C08', 'update_employee_name', $co + ['employee_id' => $f['employees']['C08']['employee_id']]);
            $blocked = waitBlocked($b, $seq, $a);
            out(['event' => 'lock', 'scenario' => 'C08', 'observed' => $blocked]);
            expect('C08', 'A committed', outcome($a->call('C08', 'commit')) === 'ok');
            $update = $b->await($seq, CALL_TIMEOUT_SECONDS);
            expect('C08', 'B employee row update waited for A, then completed', $blocked !== null && outcome($update) === 'ok', ['observed' => $blocked, 'b' => safeResult($update)]);
            idleCheck('C08', $a, $b);
            integrity('C08', $f, ['C08'], $audit, 1);

        }

        out(['event' => 'all_scenarios_complete', 'scenarios' => $GLOBALS['selectedScenarios']]);
    }
} catch (StopRun $e) {
    $stopped = $e->getMessage();
    out(['event' => 'stopped', 'reason' => $stopped]);
} catch (Throwable $e) {
    $stopped = class_basename($e);
    out(['event' => 'stopped', 'reason' => 'harness error '.class_basename($e)]);
} finally {
    foreach ([$a, $b] as $worker) {
        if ($worker instanceof Worker) {
            try {
                $worker->call('CLEANUP', 'rollback', [], 5.0);
            } catch (Throwable) {
                // No transaction open, or the worker is gone; stop() below ends it either way.
            }
            $worker->stop();
        }
    }
    usleep(500000);
    $leftover = obs()->select("select pid, state, application_name from pg_stat_activity where datname = ? and application_name like 'next-hrms-salary-conc-%' and pid <> pg_backend_pid()", [TARGET_DATABASE]);
    out(['event' => 'final', 'stopped' => $stopped, 'checks' => count($results), 'failed' => count(array_filter($results, fn ($r) => ! $r['pass'])),
        'schema' => schemaState(), 'counts' => salaryCounts(), 'R' => rChecks(), 'leftover_harness_sessions' => count($leftover),
        'workers_running' => array_values(array_filter([$a?->running() ? 'A' : null, $b?->running() ? 'B' : null]))]);
}
exit($stopped === null ? 0 : 1);
