<?php

namespace App\Console\Commands;

use App\Uat\UatJobObject;
use App\Uat\UatRuntimeGuard;
use App\Uat\UatStorageAcl;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * PAY-M1c-T1D-1S: guarded launcher for the UAT backend on 127.0.0.1:8785.
 *
 * The operator supplies every UAT setting in the process environment
 * (HRMS_UAT_DATABASE_ONLY=1, the UAT database and runtime role, a separate
 * APP_KEY, LARAVEL_STORAGE_PATH, session and log settings, DB_MASK_BINDINGS).
 * Nothing is read from or written to .env, and no credentials or runtime files
 * are created here. Before serving, the command refuses unless the full guard
 * passes against the live database, the storage directory is restricted, the
 * port is free and the serving PHP process accepts the required settings. The
 * PHP settings are passed with -d to the serving process itself and are
 * re-checked by RequireUatDatabase on every request.
 *
 * PAY-M1c-T1D-2S (L3, L4, L7): storage identity and ACLs are verified by SID
 * (UatStorageAcl) before the serving child starts; the launcher then supervises
 * the child it owns, re-verifies storage every 300 seconds against the launch
 * baseline and stops only that child when verification fails, changes or
 * cannot complete. Process creation, port probing and timing go through narrow
 * protected seams so refusal paths can be proven side-effect free.
 *
 * PAY-M1c-T1D-2S-F1 (F5): before any serving child is created the launcher
 * joins a kill-on-close Job Object (UatJobObject), so forced termination of
 * the launcher also ends the serving child. That needs FFI in the launcher
 * process only:
 *   php -d extension=ffi -d ffi.enable=true artisan hrms:serve-uat-database
 * Without it the launcher refuses (job_object_unavailable).
 *
 * The browser frontend (127.0.0.1:8784) is served separately by
 * `npx vite preview --config vite.uat.config.ts` run from the frontend/
 * directory, which proxies to this backend.
 */
class ServeUatDatabase extends Command
{
    protected $signature = 'hrms:serve-uat-database
        {--check : Run every refusal check and exit without serving}';

    protected $description = 'Serve the guarded UAT backend (proedge_new_hrms_uat) on 127.0.0.1:8785 without changing .env.';

    /** -d settings for the serving process. */
    public const PHP_SETTINGS = [
        'zend.exception_ignore_args' => 'On',
        'display_errors' => 'Off',
        'display_startup_errors' => 'Off',
        'expose_php' => 'Off',
        'log_errors' => 'On',
        // PAY-M1c-T1D-2S-F1 (F5): FFI is enabled for the launcher only, never in the serving child.
        'ffi.enable' => 'false',
        // PAY-M1c-T1D-4-F1: the cli-server SAPI does not copy the process environment into $_SERVER, and a
        // variables_order without "E" leaves $_ENV empty, so Laravel's storagePath() could not see
        // LARAVEL_STORAGE_PATH and fell back to the repository storage (refused by the guard).
        'variables_order' => 'EGPCS',
    ];

    /** PAY-M1c-T1D-2S (L4): storage re-verification interval while serving. */
    public const MONITOR_INTERVAL_SECONDS = 300;

    public const CHILD_STOP_TIMEOUT_SECONDS = 10;

    private bool $interrupted = false;

    public function handle(UatRuntimeGuard $guard, UatStorageAcl $acl, UatJobObject $job): int
    {
        if (PHP_VERSION_ID < 80300) {
            return $this->refuse(['php_version']);
        }
        if (UatRuntimeGuard::flagState() !== 'on') {
            return $this->refuse(['guard_not_enabled']);
        }

        $refusals = $guard->launchRefusals();
        if ($refusals !== []) {
            return $this->refuse($refusals);
        }

        // PAY-M1c-T1D-4-F1: Symfony Process writes its Windows output files (sf_proc_*) to sys_get_temp_dir() of
        // this launcher process; no process is created unless that directory is inside the approved storage.
        $output = self::processOutputRefusals(sys_get_temp_dir(), $this->laravel->storagePath());
        if ($output !== []) {
            return $this->refuse($output);
        }
        $storage = $this->storageSecurity($this->laravel->storagePath(), $this->laravel->basePath(), $acl);
        if ($storage['refusals'] !== []) {
            return $this->refuse($storage['refusals']);
        }
        $checks = array_merge(
            $this->servingPhpRefusals(),
            $this->portRefusals(UatRuntimeGuard::BACKEND_PORT),
        );
        if ($checks !== []) {
            return $this->refuse($checks);
        }
        // PAY-M1c-T1D-2S-F1 (F5): the launcher joins a kill-on-close Job Object before any serving child exists.
        $jobRefusals = $job->protectCurrentProcess();
        if ($jobRefusals !== []) {
            return $this->refuse($jobRefusals);
        }

        $this->info('UAT preflight passed: configuration, live database identity, storage, PHP settings, port and job object.');
        if ($this->option('check')) {
            return self::SUCCESS;
        }

        $this->info('Serving the UAT backend on '.UatRuntimeGuard::HOST.':'.UatRuntimeGuard::BACKEND_PORT.'. Every request is re-checked by the UAT guard; storage is re-checked every '.self::MONITOR_INTERVAL_SECONDS.' seconds.');
        // PAY-M1c-T1D-1S-F1: npm exec runs in the current directory, so the frontend directory is named explicitly.
        $this->line('Frontend (127.0.0.1:'.UatRuntimeGuard::FRONTEND_PORT.'): in a separate terminal, from the frontend working directory');
        $this->line('  Set-Location "'.$this->laravel->basePath('frontend').'"; npx vite preview --config vite.uat.config.ts');

        $process = $this->createProcess($this->serverCommand(), $this->laravel->publicPath(), $this->childEnvironment(), null);

        return $this->supervise($process, $acl, $job, $this->laravel->storagePath(), $this->laravel->basePath(), (string) $storage['baseline']);
    }

    /**
     * @return list<string>
     */
    public function serverCommand(): array
    {
        $command = [PHP_BINARY];
        foreach (self::PHP_SETTINGS as $name => $value) {
            $command[] = '-d';
            $command[] = $name.'='.$value;
        }

        return array_merge($command, [
            '-S', UatRuntimeGuard::HOST.':'.UatRuntimeGuard::BACKEND_PORT,
            $this->laravel->basePath('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'),
        ]);
    }

    /**
     * Inherits the operator's environment; conflicting guard flags, worker
     * settings and (PAY-M1c-T1D-2S, L1) any libpq PG* or DATABASE_URL variable
     * are removed (false unsets a variable in the child). The launcher has
     * already refused when any of those were present.
     *
     * @return array<string, string|false>
     */
    public function childEnvironment(): array
    {
        $environment = [UatRuntimeGuard::FLAG => '1', 'PHP_CLI_SERVER_WORKERS' => false];
        foreach (UatRuntimeGuard::CONFLICTING_FLAGS as $flag) {
            $environment[$flag] = false;
        }
        $names = UatRuntimeGuard::environmentNames();
        foreach (array_merge(UatRuntimeGuard::libpqOverrideNames($names), UatRuntimeGuard::databaseUrlNames($names), ['DATABASE_URL']) as $name) {
            $environment[$name] = false;
        }

        return $environment;
    }

    /**
     * PAY-M1c-T1D-2S (L4): runs the owned serving child and re-verifies the
     * storage every MONITOR_INTERVAL_SECONDS. Any refusal, baseline change,
     * monitor error, operator interrupt or launcher exception stops only this
     * child. The finally block and a shutdown function stop it on every exit
     * path PHP can still run; see the residual note in the T1D-2S report.
     */
    protected function supervise(Process $process, UatStorageAcl $acl, UatJobObject $job, string $storage, string $base, string $baseline): int
    {
        $this->installInterruptHandler();
        register_shutdown_function(function () use ($process): void {
            $this->stopOwnedChild($process);
        });
        try {
            if (! $job->isProtected()) {
                return $this->refuse(['job_object_unavailable']);
            }
            $process->start(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });
            // F5: the started child (Symfony's cmd.exe wrapper) must be a member of the launcher's job.
            if (! $job->processInJob($process->getPid())) {
                return $this->stopServing($process, ['job_object_child_unprotected']);
            }
            $nextCheck = $this->clock() + self::MONITOR_INTERVAL_SECONDS;
            while ($process->isRunning()) {
                if ($this->interrupted) {
                    return $this->stopServing($process, ['operator_interrupt']);
                }
                $this->pause();
                if ($this->clock() < $nextCheck) {
                    continue;
                }
                $codes = $this->monitorRefusals($acl, $storage, $base, $baseline);
                if ($codes !== []) {
                    return $this->stopServing($process, $codes);
                }
                $nextCheck = $this->clock() + self::MONITOR_INTERVAL_SECONDS;
            }

            return $process->getExitCode() === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            return $this->stopServing($process, ['monitor_failure']);
        } finally {
            $this->stopOwnedChild($process);
        }
    }

    /**
     * @return list<string>
     */
    protected function monitorRefusals(UatStorageAcl $acl, string $storage, string $base, string $baseline): array
    {
        try {
            $result = $acl->check($storage, $base);
        } catch (Throwable) {
            return ['monitor_failure'];
        }
        if ($result['refusals'] !== []) {
            return $result['refusals'];
        }
        if ($baseline === '' || ! is_string($result['baseline']) || ! hash_equals($baseline, $result['baseline'])) {
            return ['storage_acl_changed'];
        }

        return [];
    }

    /**
     * PAY-M1c-T1D-4-F1: the process-output (temporary) directory must be an existing directory strictly inside
     * the approved storage root, compared on canonical paths; its ACL is the storage tree's, verified by
     * UatStorageAcl. NUL bytes, missing directories and the storage root itself are refused.
     *
     * @return list<string>
     */
    public static function processOutputRefusals(string $tempDir, string $storage): array
    {
        if (UatRuntimeGuard::containsNul($tempDir) || UatRuntimeGuard::containsNul($storage)) {
            return ['process_output_not_restricted'];
        }
        $temp = realpath($tempDir);
        $root = realpath($storage);
        if ($temp === false || $root === false || ! is_dir($temp)) {
            return ['process_output_not_restricted'];
        }
        $plain = fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', $path)), '/');

        return $plain($temp) !== $plain($root) && str_starts_with($plain($temp).'/', $plain($root).'/') ? [] : ['process_output_not_restricted'];
    }

    /** Seam for tests (L7): every child process of this command is created here. */
    protected function createProcess(array $command, ?string $cwd, ?array $environment, ?float $timeout): Process
    {
        return new Process($command, $cwd, $environment, null, $timeout);
    }

    /** Seam for tests (L7): the only port probe. */
    protected function portIsOpen(int $port): bool
    {
        $socket = @fsockopen(UatRuntimeGuard::HOST, $port, $errno, $error, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    protected function clock(): int
    {
        return time();
    }

    protected function pause(): void
    {
        sleep(1);
    }

    /**
     * The serving binary must accept and report the required settings.
     *
     * @return list<string>
     */
    private function servingPhpRefusals(): array
    {
        $command = [PHP_BINARY];
        foreach (self::PHP_SETTINGS as $name => $value) {
            $command[] = '-d';
            $command[] = $name.'='.$value;
        }
        $command[] = '-r';
        $command[] = 'echo json_encode(["zend.exception_ignore_args" => ini_get("zend.exception_ignore_args"), "display_errors" => ini_get("display_errors"), "expose_php" => ini_get("expose_php")]);';
        try {
            $probe = $this->createProcess($command, null, null, 30);
            $probe->run();
            $ini = json_decode($probe->getOutput(), true);
        } catch (Throwable) {
            return ['php_runtime_settings'];
        }
        if (! $probe->isSuccessful() || ! is_array($ini)) {
            return ['php_runtime_settings'];
        }

        return UatRuntimeGuard::runtimeSettingRefusals($ini);
    }

    /**
     * The storage root and the directories Laravel writes to must already
     * exist (this command creates nothing). PAY-M1c-T1D-2S (L2, L3): identity,
     * drive, alias and SID-based ACL verification replace the earlier
     * name-based icacls check; it returns the baseline for monitoring.
     *
     * @return array{refusals: list<string>, baseline: ?string}
     */
    private function storageSecurity(string $storage, string $base, UatStorageAcl $acl): array
    {
        foreach (array_merge([''], UatStorageAcl::REQUIRED_DIRECTORIES) as $relative) {
            $path = $relative === '' ? $storage : $storage.'/'.$relative;
            if (! is_dir($path) || ! is_writable($path)) {
                return ['refusals' => ['storage_not_ready'], 'baseline' => null];
            }
        }
        try {
            return $acl->check($storage, $base);
        } catch (Throwable) {
            return ['refusals' => ['storage_identity_unverifiable'], 'baseline' => null];
        }
    }

    /**
     * @return list<string>
     */
    private function portRefusals(int $port): array
    {
        return $this->portIsOpen($port) ? ['port_in_use'] : [];
    }

    protected function installInterruptHandler(): void
    {
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(function (): void {
                $this->interrupted = true;
            });
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function stopServing(Process $process, array $codes): int
    {
        $stopped = $this->stopOwnedChild($process);
        $this->error('Stopped the UAT backend. Refusal: '.implode(', ', array_values(array_unique($codes))).'.');
        if (! $stopped) {
            $this->error('The UAT backend process could not be confirmed stopped; stop it before continuing.');
        }

        return self::FAILURE;
    }

    /** Stops only the child this command started. True when it is not running afterwards. */
    private function stopOwnedChild(Process $process): bool
    {
        try {
            if ($process->isStarted() && $process->isRunning()) {
                $process->stop(self::CHILD_STOP_TIMEOUT_SECONDS);
            }

            return ! $process->isRunning();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function refuse(array $codes): int
    {
        $this->error('Refusing to serve the UAT backend. Nothing was started. Refusal: '.implode(', ', array_values(array_unique($codes))).'.');

        return self::FAILURE;
    }
}
