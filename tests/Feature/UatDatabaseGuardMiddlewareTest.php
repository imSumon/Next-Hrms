<?php

namespace Tests\Feature;

use App\Console\Commands\ServeUatDatabase;
use App\Http\Middleware\RequireLocalTestDatabase;
use App\Http\Middleware\RequireUatDatabase;
use App\Uat\UatIdentityProbe;
use App\Uat\UatJobObject;
use App\Uat\UatRuntimeGuard;
use App\Uat\UatStorageAcl;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/**
 * PAY-M1c-T1D-1S: the UAT guard middleware and launcher, exercised with
 * container fakes and facade mocks only. No test here opens a database
 * connection, starts a server or reads credentials.
 */
class UatDatabaseGuardMiddlewareTest extends TestCase
{
    private const SECRET_LOOKING_DETAIL = 'SQLSTATE[08006] password=leaked-secret host=10.0.0.8 select * from users';

    protected function tearDown(): void
    {
        $this->setFlag(null);
        parent::tearDown();
    }

    private function setFlag(?string $value): void
    {
        if ($value === null) {
            unset($_ENV[UatRuntimeGuard::FLAG], $_SERVER[UatRuntimeGuard::FLAG]);
            putenv(UatRuntimeGuard::FLAG);

            return;
        }
        $_ENV[UatRuntimeGuard::FLAG] = $value;
        $_SERVER[UatRuntimeGuard::FLAG] = $value;
        putenv(UatRuntimeGuard::FLAG.'='.$value);
    }

    private function handleRequest(): Response
    {
        return (new RequireUatDatabase)->handle(Request::create('/api/company/context'), fn () => response('passed', 200));
    }

    private function fakeGuard(array|RuntimeException $result): void
    {
        $this->app->instance(UatRuntimeGuard::class, new class($result) extends UatRuntimeGuard
        {
            public function __construct(private array|RuntimeException $result) {}

            public function refusals(): array
            {
                if ($this->result instanceof RuntimeException) {
                    throw $this->result;
                }

                return $this->result;
            }
        });
    }

    private function assertSanitizedRefusal(Response $response): void
    {
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['message' => UatRuntimeGuard::REFUSAL_MESSAGE], json_decode((string) $response->getContent(), true));
        $this->assertStringNotContainsString('leaked-secret', (string) $response->getContent());
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        $this->assertStringNotContainsString(UatRuntimeGuard::DATABASE, (string) $response->getContent());
        $this->assertNull($response->headers->getCookies()[0] ?? null);
    }

    public function test_without_the_flag_a_non_uat_process_is_unchanged(): void
    {
        $this->assertSame('off', UatRuntimeGuard::flagState());
        $this->fakeGuard(new RuntimeException('the guard must not be consulted'));

        $this->assertSame('passed', $this->handleRequest()->getContent());
    }

    public function test_the_uat_database_without_the_flag_is_refused(): void
    {
        $default = config('database.default');
        config(['database.connections.'.$default.'.database' => UatRuntimeGuard::DATABASE]);

        $this->assertSanitizedRefusal($this->handleRequest());
    }

    public function test_an_invalid_flag_value_is_refused_not_ignored(): void
    {
        foreach (['true', 'yes', '2'] as $value) {
            $this->setFlag($value);
            $this->assertSame('invalid', UatRuntimeGuard::flagState());
            $this->assertSanitizedRefusal($this->handleRequest());
        }
    }

    public function test_a_guard_refusal_returns_only_the_fixed_body(): void
    {
        $this->setFlag('1');
        $this->fakeGuard(['wrong_database', 'superuser_runtime']);

        $response = $this->handleRequest();

        $this->assertSanitizedRefusal($response);
        $this->assertStringNotContainsString('wrong_database', (string) $response->getContent());
    }

    public function test_a_guard_failure_is_refused_without_exception_detail(): void
    {
        $this->setFlag('1');
        $this->fakeGuard(new RuntimeException(self::SECRET_LOOKING_DETAIL));

        $this->assertSanitizedRefusal($this->handleRequest());
    }

    public function test_a_passing_guard_lets_the_request_continue(): void
    {
        $this->setFlag('1');
        $this->fakeGuard([]);

        $this->assertSame('passed', $this->handleRequest()->getContent());
    }

    public function test_a_connection_failure_in_the_identity_probe_yields_no_identity(): void
    {
        DB::shouldReceive('connection')->andThrow(new RuntimeException(self::SECRET_LOOKING_DETAIL));

        $identity = (new UatIdentityProbe)->read();

        $this->assertNull($identity);
        $this->assertSame(['identity_unavailable'], UatRuntimeGuard::identityRefusals($identity));
    }

    public function test_an_unreadable_system_identifier_is_unverifiable(): void
    {
        $connection = \Mockery::mock();
        $connection->shouldReceive('selectOne')->once()->andReturn((object) [
            'database_name' => UatRuntimeGuard::DATABASE, 'server_address' => '127.0.0.1', 'server_port' => 5432,
            'current_role_name' => UatRuntimeGuard::RUNTIME_ROLE, 'session_role_name' => UatRuntimeGuard::RUNTIME_ROLE,
            'is_superuser' => false, 'has_privileged_attributes' => false, 'owns_database' => false, 'owns_objects' => false,
        ]);
        $connection->shouldReceive('selectOne')->once()->andThrow(new RuntimeException('permission denied for function pg_control_system'));
        DB::shouldReceive('connection')->andReturn($connection);

        $identity = (new UatIdentityProbe)->read();

        $this->assertNull($identity['system_identifier']);
        $this->assertSame(['system_identifier_unverifiable'], UatRuntimeGuard::identityRefusals($identity));
    }

    public function test_the_live_identity_is_not_read_while_the_configuration_is_refused(): void
    {
        $this->setFlag('1');
        $probe = new class extends UatIdentityProbe
        {
            public int $reads = 0;

            public function read(): ?array
            {
                $this->reads++;

                return null;
            }
        };

        $refusals = (new UatRuntimeGuard($probe))->refusals();

        $this->assertNotSame([], $refusals);
        $this->assertContains('wrong_app_env', $refusals);
        $this->assertSame(0, $probe->reads);
    }

    public function test_the_facts_read_the_effective_configuration(): void
    {
        config([
            'database.connections.pgsql.mask_bindings_in_exception_messages' => true,
            'session.cookie' => UatRuntimeGuard::SESSION_COOKIE,
        ]);
        config(['database.default' => 'pgsql']);

        $facts = UatRuntimeGuard::facts();

        $this->assertTrue($facts['mask_bindings']);
        $this->assertSame(UatRuntimeGuard::SESSION_COOKIE, $facts['session_cookie']);
        $this->assertSame('pgsql', $facts['default_connection']);
        $this->assertSame('testing', $facts['app_env']);
    }

    public function test_binding_masking_is_off_by_default_outside_uat(): void
    {
        $this->assertArrayHasKey('mask_bindings_in_exception_messages', config('database.connections.pgsql'));
        $this->assertFalse(config('database.connections.pgsql.mask_bindings_in_exception_messages'));
    }

    public function test_the_uat_guard_runs_before_the_unchanged_test_database_guard(): void
    {
        $global = $this->app->make(Kernel::class)->getGlobalMiddleware();

        $uat = array_search(RequireUatDatabase::class, $global, true);
        $test = array_search(RequireLocalTestDatabase::class, $global, true);
        $this->assertNotFalse($uat);
        $this->assertNotFalse($test);
        $this->assertLessThan($test, $uat);
    }

    public function test_the_launcher_refuses_without_the_flag_and_starts_nothing(): void
    {
        $this->artisan('hrms:serve-uat-database', ['--check' => true])->assertExitCode(1);
    }

    public function test_the_launcher_refuses_a_non_uat_configuration_before_reading_identity(): void
    {
        $this->setFlag('1');
        $probe = new class extends UatIdentityProbe
        {
            public int $reads = 0;

            public function read(): ?array
            {
                $this->reads++;

                return null;
            }
        };
        $this->app->instance(UatRuntimeGuard::class, new UatRuntimeGuard($probe));

        $this->artisan('hrms:serve-uat-database', ['--check' => true])->assertExitCode(1);
        $this->assertSame(0, $probe->reads);
    }

    public function test_the_serving_process_gets_the_php_settings_and_no_conflicting_flags(): void
    {
        $command = $this->app->make(ServeUatDatabase::class);
        $command->setLaravel($this->app);

        $server = $command->serverCommand();
        $this->assertSame(PHP_BINARY, $server[0]);
        foreach (['zend.exception_ignore_args=On', 'display_errors=Off', 'expose_php=Off'] as $setting) {
            $index = array_search($setting, $server, true);
            $this->assertNotFalse($index, $setting);
            $this->assertSame('-d', $server[$index - 1]);
        }
        $this->assertContains('127.0.0.1:8785', $server);
        $this->assertNotContains('0.0.0.0:8785', $server);

        $environment = $command->childEnvironment();
        $this->assertSame('1', $environment[UatRuntimeGuard::FLAG]);
        foreach (UatRuntimeGuard::CONFLICTING_FLAGS as $flag) {
            $this->assertFalse($environment[$flag], $flag);
        }
        $this->assertArrayNotHasKey('DB_PASSWORD', $environment);
        $this->assertArrayNotHasKey('APP_KEY', $environment);
    }

    // PAY-M1c-T1D-2S (L1, L4, L7) ---------------------------------------------

    private function countingProbe(): UatIdentityProbe
    {
        return new class extends UatIdentityProbe
        {
            public int $reads = 0;

            public function read(): ?array
            {
                $this->reads++;

                return null;
            }
        };
    }

    /**
     * @return array{0: RecordingUatLauncher, 1: BufferedOutput}
     */
    private function launcherWithOutput(): array
    {
        $launcher = new RecordingUatLauncher;
        $launcher->setLaravel($this->app);
        $buffer = new BufferedOutput;
        $launcher->setOutput(new OutputStyle(new ArrayInput([]), $buffer));

        return [$launcher, $buffer];
    }

    public function test_the_launcher_without_the_flag_refuses_with_no_side_effects(): void
    {
        foreach ([null, 'yes'] as $flag) {
            foreach ([['--check' => true], []] as $arguments) {
                $this->setFlag($flag);
                $probe = $this->countingProbe();
                $this->app->instance(UatRuntimeGuard::class, new UatRuntimeGuard($probe));
                $acl = new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'unused']]);
                $this->app->instance(UatStorageAcl::class, $acl);
                $job = new FakeLauncherJob;
                $this->app->instance(UatJobObject::class, $job);
                $launcher = new RecordingUatLauncher;
                $launcher->setLaravel($this->app);
                $buffer = new BufferedOutput;

                $exit = $launcher->run(new ArrayInput($arguments), $buffer);
                $output = $buffer->fetch();
                $label = var_export($flag, true).' '.json_encode($arguments);

                $this->assertSame(1, $exit, $label);
                $this->assertSame(0, $probe->reads, $label.': database identity probes');
                $this->assertSame([], $launcher->processes, $label.': processes created');
                $this->assertSame(0, $launcher->portProbes, $label.': port probes');
                $this->assertSame(0, $acl->checks, $label.': storage probes');
                $this->assertSame(0, $job->protections, $label.': job object calls');
                $this->assertStringContainsString('Nothing was started. Refusal: guard_not_enabled.', $output, $label);
                $this->assertStringNotContainsString(UatRuntimeGuard::DATABASE, $output, $label);
                $this->assertStringNotContainsStringIgnoringCase('password', $output, $label);
            }
        }
    }

    public function test_the_launcher_refuses_a_non_uat_configuration_with_no_process_port_or_storage_probe(): void
    {
        $this->setFlag('1');
        $probe = $this->countingProbe();
        $this->app->instance(UatRuntimeGuard::class, new UatRuntimeGuard($probe));
        $acl = new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'unused']]);
        $this->app->instance(UatStorageAcl::class, $acl);
        $job = new FakeLauncherJob;
        $this->app->instance(UatJobObject::class, $job);
        $launcher = new RecordingUatLauncher;
        $launcher->setLaravel($this->app);

        $this->assertSame(1, $launcher->run(new ArrayInput(['--check' => true]), new BufferedOutput));
        $this->assertSame(0, $probe->reads);
        $this->assertSame([], $launcher->processes);
        $this->assertSame(0, $launcher->portProbes);
        $this->assertSame(0, $acl->checks);
        $this->assertSame(0, $job->protections);
    }

    public function test_the_serving_child_receives_the_process_environment_in_env(): void
    {
        $command = $this->app->make(ServeUatDatabase::class);
        $command->setLaravel($this->app);
        $server = $command->serverCommand();

        $index = array_search('variables_order=EGPCS', $server, true);
        $this->assertNotFalse($index, 'PAY-M1c-T1D-4-F1: cli-server needs $_ENV for LARAVEL_STORAGE_PATH');
        $this->assertSame('-d', $server[$index - 1]);
    }

    public function test_process_output_must_stay_inside_the_approved_storage(): void
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'t1d4f1-'.bin2hex(random_bytes(4));
        $storage = $base.DIRECTORY_SEPARATOR.'storage';
        $inside = $storage.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'process-output';
        $sibling = $base.DIRECTORY_SEPARATOR.'storage-evil';
        mkdir($inside, 0700, true);
        mkdir($sibling, 0700, true);
        try {
            $this->assertSame([], ServeUatDatabase::processOutputRefusals($inside, $storage));
            $this->assertSame([], ServeUatDatabase::processOutputRefusals(strtoupper($inside), str_replace('\\', '/', $storage)), 'case and slashes are normalised');
            foreach ([
                'storage root itself' => $storage,
                'outside (system temp)' => sys_get_temp_dir(),
                'sibling with a shared prefix' => $sibling,
                'missing directory' => $storage.DIRECTORY_SEPARATOR.'missing',
                'NUL byte' => $inside."\0",
            ] as $label => $candidate) {
                $this->assertSame(['process_output_not_restricted'], ServeUatDatabase::processOutputRefusals($candidate, $storage), $label);
            }
        } finally {
            @rmdir($inside);
            @rmdir(dirname($inside));
            @rmdir($storage);
            @rmdir($sibling);
            @rmdir($base);
        }
    }

    public function test_the_serving_child_runs_with_ffi_disabled(): void
    {
        $command = $this->app->make(ServeUatDatabase::class);
        $command->setLaravel($this->app);
        $server = $command->serverCommand();

        $index = array_search('ffi.enable=false', $server, true);
        $this->assertNotFalse($index);
        $this->assertSame('-d', $server[$index - 1]);
        $this->assertNotContains('extension=ffi', $server);
        $this->assertNotContains('ffi.enable=true', $server);
    }

    public function test_serving_is_refused_without_job_object_protection(): void
    {
        [$launcher, $buffer] = $this->launcherWithOutput();
        $child = new FakeServingProcess(1000);

        $exit = $launcher->superviseWith($child, new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'b']]), 'b', new FakeLauncherJob(protectedJob: false));

        $this->assertSame(1, $exit);
        $this->assertFalse($child->isStarted(), 'no serving child is started without the job');
        $this->assertStringContainsString('Nothing was started. Refusal: job_object_unavailable.', $buffer->fetch());
    }

    public function test_a_serving_child_outside_the_job_is_stopped(): void
    {
        [$launcher, $buffer] = $this->launcherWithOutput();
        $child = new FakeServingProcess(1000);
        $job = new FakeLauncherJob(childInJob: false);
        $acl = new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'b']]);

        $this->assertSame(1, $launcher->superviseWith($child, $acl, 'b', $job));
        $this->assertSame([4242], $job->checkedPids);
        $this->assertSame(1, $child->stops);
        $this->assertSame(0, $acl->checks);
        $this->assertStringContainsString('Refusal: job_object_child_unprotected.', $buffer->fetch());
    }

    public function test_the_serving_child_never_inherits_libpq_or_database_url_variables(): void
    {
        $names = ['PGOPTIONS', 'PGSERVICE', 'DATABASE_URL'];
        try {
            foreach ($names as $name) {
                putenv($name.'=pay-m1c-t1d-2s-test');
                $_ENV[$name] = 'pay-m1c-t1d-2s-test';
            }
            $command = $this->app->make(ServeUatDatabase::class);
            $environment = $command->childEnvironment();
            foreach ($names as $name) {
                $this->assertArrayHasKey($name, $environment, $name);
                $this->assertFalse($environment[$name], $name);
            }
            $this->assertNotContains('pay-m1c-t1d-2s-test', $environment);
        } finally {
            foreach ($names as $name) {
                putenv($name);
                unset($_ENV[$name]);
            }
        }
    }

    public function test_an_acl_change_between_checks_stops_the_owned_child(): void
    {
        [$launcher, $buffer] = $this->launcherWithOutput();
        $child = new FakeServingProcess(1000);
        $acl = new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'changed-baseline']]);

        $exit = $launcher->superviseWith($child, $acl, 'launch-baseline');
        $output = $buffer->fetch();

        $this->assertSame(1, $exit);
        $this->assertSame(1, $acl->checks);
        $this->assertSame(ServeUatDatabase::MONITOR_INTERVAL_SECONDS / 60, $launcher->pauses, 'first re-check only after the interval');
        $this->assertSame(1, $child->stops);
        $this->assertFalse($child->isRunning());
        $this->assertStringContainsString('Stopped the UAT backend. Refusal: storage_acl_changed.', $output);
        $this->assertStringNotContainsString('baseline', $output);
    }

    public function test_a_monitor_refusal_or_failure_stops_the_owned_child(): void
    {
        $cases = [
            'policy refusal' => [['refusals' => ['storage_not_restricted'], 'baseline' => null], 'storage_not_restricted'],
            'probe unverifiable' => [['refusals' => ['storage_identity_unverifiable'], 'baseline' => null], 'storage_identity_unverifiable'],
            'probe timeout' => [new ProcessTimedOutException(new Process(['pay-m1c-t1d-2s-fake']), ProcessTimedOutException::TYPE_GENERAL), 'monitor_failure'],
            'probe exception' => [new RuntimeException('probe failed at D:\\secret-path with S-1-5-21-1-2-3-500'), 'monitor_failure'],
            'missing baseline' => [['refusals' => [], 'baseline' => null], 'storage_acl_changed'],
        ];
        foreach ($cases as $label => [$result, $code]) {
            [$launcher, $buffer] = $this->launcherWithOutput();
            $child = new FakeServingProcess(1000);

            $exit = $launcher->superviseWith($child, new ScriptedStorageAcl([$result]), 'launch-baseline');
            $output = $buffer->fetch();

            $this->assertSame(1, $exit, $label);
            $this->assertSame(1, $child->stops, $label);
            $this->assertStringContainsString('Refusal: '.$code.'.', $output, $label);
            $this->assertStringNotContainsString('secret-path', $output, $label);
            $this->assertStringNotContainsString('S-1-5-21', $output, $label);
        }
    }

    public function test_passing_checks_continue_until_the_child_exits_on_its_own(): void
    {
        [$launcher] = $this->launcherWithOutput();
        $child = new FakeServingProcess(12);
        $acl = new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'launch-baseline']]);

        $this->assertSame(0, $launcher->superviseWith($child, $acl, 'launch-baseline'));
        $this->assertSame(2, $acl->checks, '12 one-minute polls give re-checks at 300 and 600 seconds');
        $this->assertSame(0, $child->stops);
    }

    public function test_a_launcher_exception_cannot_leave_an_unmanaged_child(): void
    {
        [$launcher, $buffer] = $this->launcherWithOutput();
        $child = new FakeServingProcess(1000, startFailure: new RuntimeException('start failed with secret detail'));

        $this->assertSame(1, $launcher->superviseWith($child, new ScriptedStorageAcl([['refusals' => [], 'baseline' => 'b']]), 'b'));
        $this->assertFalse($child->isRunning());
        $output = $buffer->fetch();
        $this->assertStringContainsString('Refusal: monitor_failure.', $output);
        $this->assertStringNotContainsString('secret detail', $output);

        [$launcher, $buffer] = $this->launcherWithOutput();
        $stubborn = new FakeServingProcess(1000, ignoresStop: true);
        $this->assertSame(1, $launcher->superviseWith($stubborn, new ScriptedStorageAcl([['refusals' => ['storage_not_restricted'], 'baseline' => null]]), 'b'));
        $this->assertStringContainsString('could not be confirmed stopped', $buffer->fetch());
    }
}

/**
 * PAY-M1c-T1D-2S: launcher double. Every process, port probe and clock tick
 * is recorded instead of performed; nothing is started or opened.
 */
class RecordingUatLauncher extends ServeUatDatabase
{
    /** @var list<array<int, string>> */
    public array $processes = [];

    public int $portProbes = 0;

    public int $now = 0;

    public int $pauses = 0;

    protected function createProcess(array $command, ?string $cwd, ?array $environment, ?float $timeout): Process
    {
        $this->processes[] = $command;

        return new FakeServingProcess(0);
    }

    protected function portIsOpen(int $port): bool
    {
        $this->portProbes++;

        return false;
    }

    protected function clock(): int
    {
        return $this->now;
    }

    protected function pause(): void
    {
        $this->pauses++;
        $this->now += 60;
    }

    protected function installInterruptHandler(): void {}

    public function superviseWith(Process $process, UatStorageAcl $acl, string $baseline, ?UatJobObject $job = null): int
    {
        return $this->supervise($process, $acl, $job ?? new FakeLauncherJob, 'D:\\uat-runtime\\storage', 'D:\\repo', $baseline);
    }
}

/**
 * PAY-M1c-T1D-2S-F1: Job Object double; no FFI, job or handle is used.
 */
class FakeLauncherJob extends UatJobObject
{
    public int $protections = 0;

    /** @var list<int|null> */
    public array $checkedPids = [];

    public function __construct(private bool $protectedJob = true, private bool $childInJob = true) {}

    public function protectCurrentProcess(): array
    {
        $this->protections++;

        return $this->protectedJob ? [] : ['job_object_failed'];
    }

    public function isProtected(): bool
    {
        return $this->protectedJob;
    }

    public function processInJob(?int $pid): bool
    {
        $this->checkedPids[] = $pid;

        return $this->childInJob;
    }
}

/**
 * Storage ACL double returning scripted results (the last one repeats).
 */
class ScriptedStorageAcl extends UatStorageAcl
{
    public int $checks = 0;

    /**
     * @param  list<array{refusals: list<string>, baseline: ?string}|Throwable>  $results
     */
    public function __construct(private array $results) {}

    public function check(string $storage, string $base): array
    {
        $result = $this->results[min($this->checks, count($this->results) - 1)];
        $this->checks++;
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    public function inspect(string $storage, string $base): ?array
    {
        throw new RuntimeException('The scripted storage ACL double never probes.');
    }
}

/**
 * Serving-process double: "runs" for a number of isRunning() polls and never
 * starts a real process.
 */
class FakeServingProcess extends Process
{
    public int $stops = 0;

    private bool $started = false;

    private bool $stopped = false;

    public function __construct(private int $polls, private ?Throwable $startFailure = null, private bool $ignoresStop = false)
    {
        parent::__construct(['pay-m1c-t1d-2s-fake-server']);
    }

    public function start(?callable $callback = null, array $env = []): void
    {
        if ($this->startFailure !== null) {
            throw $this->startFailure;
        }
        $this->started = true;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isRunning(): bool
    {
        if (! $this->started || $this->stopped || $this->polls <= 0) {
            return false;
        }
        $this->polls--;

        return true;
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        if ($this->started && ! $this->stopped) {
            $this->stops++;
        }
        $this->stopped = ! $this->ignoresStop;

        return 0;
    }

    public function getExitCode(): ?int
    {
        return 0;
    }

    public function getPid(): ?int
    {
        return $this->started ? 4242 : null;
    }
}
