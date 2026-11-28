<?php

namespace Tests\Unit;

use App\Uat\UatJobObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * PAY-M1c-T1D-2S-F1 (F5): Job Object initialisation, verification, assignment
 * order, handle lifecycle and refusals. Every Win32 call is replaced by a
 * scripted double; no FFI call, job, handle or process is touched.
 */
class UatJobObjectTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $results
     */
    private function job(array $results = []): ScriptedJobObject
    {
        return new ScriptedJobObject(array_replace([
            'ffiAvailable' => true,
            'createJob' => 'job-handle',
            'setKillOnClose' => true,
            'clearInheritable' => true,
            'isInheritable' => false,
            'limitFlags' => UatJobObject::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE,
            'assignCurrentProcess' => true,
            'currentProcessInJob' => true,
            'processIsInJob' => true,
        ], $results));
    }

    private function requireWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || PHP_INT_SIZE !== 8) {
            $this->markTestSkipped('Job Object protection applies to 64-bit Windows only.');
        }
    }

    public function test_the_launcher_is_assigned_only_after_the_job_is_configured_and_verified(): void
    {
        $this->requireWindows();
        $job = $this->job();

        $this->assertSame([], $job->protectCurrentProcess());
        $this->assertTrue($job->isProtected());
        $this->assertSame(
            ['ffiAvailable', 'createJob', 'setKillOnClose', 'clearInheritable', 'isInheritable', 'limitFlags', 'assignCurrentProcess', 'currentProcessInJob'],
            $job->calls,
        );
        $this->assertSame(0, $job->closed, 'the only job handle is never closed while the launcher runs');
    }

    public function test_protection_is_created_once(): void
    {
        $this->requireWindows();
        $job = $this->job();
        $job->protectCurrentProcess();
        $calls = count($job->calls);

        $this->assertSame([], $job->protectCurrentProcess());
        $this->assertCount($calls, $job->calls);
    }

    public function test_unavailable_ffi_refuses_without_creating_a_job(): void
    {
        $this->requireWindows();
        $job = $this->job(['ffiAvailable' => false]);

        $this->assertSame(['job_object_unavailable'], $job->protectCurrentProcess());
        $this->assertSame(['ffiAvailable'], $job->calls);
        $this->assertFalse($job->isProtected());
    }

    public function test_configuration_failures_refuse_and_close_the_unassigned_handle(): void
    {
        $this->requireWindows();
        $cases = [
            'job not created' => [['createJob' => null], 0],
            'kill-on-close not set' => [['setKillOnClose' => false], 1],
            'inherit flag not cleared' => [['clearInheritable' => false], 1],
            'handle still inheritable' => [['isInheritable' => true], 1],
            'inheritance unknown' => [['isInheritable' => null], 1],
            'limits unreadable' => [['limitFlags' => null], 1],
            'breakaway allowed' => [['limitFlags' => UatJobObject::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE | UatJobObject::JOB_OBJECT_LIMIT_BREAKAWAY_OK], 1],
            'silent breakaway allowed' => [['limitFlags' => UatJobObject::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE | UatJobObject::JOB_OBJECT_LIMIT_SILENT_BREAKAWAY_OK], 1],
            'kill-on-close missing' => [['limitFlags' => 0], 1],
        ];
        foreach ($cases as $label => [$results, $closed]) {
            $job = $this->job($results);

            $this->assertSame(['job_object_failed'], $job->protectCurrentProcess(), $label);
            $this->assertNotContains('assignCurrentProcess', $job->calls, $label);
            $this->assertSame($closed, $job->closed, $label);
            $this->assertFalse($job->isProtected(), $label);
        }
    }

    public function test_an_assignment_refused_by_an_existing_parent_job_refuses_startup(): void
    {
        $this->requireWindows();
        $job = $this->job(['assignCurrentProcess' => false]);

        $this->assertSame(['job_object_assignment_failed'], $job->protectCurrentProcess());
        $this->assertSame(1, $job->closed, 'closing is safe: the launcher never joined the job');
        $this->assertFalse($job->isProtected());
    }

    public function test_an_unverified_assignment_refuses_without_closing_the_handle(): void
    {
        $this->requireWindows();
        foreach ([false, null] as $inJob) {
            $job = $this->job(['currentProcessInJob' => $inJob]);

            $this->assertSame(['job_object_assignment_failed'], $job->protectCurrentProcess());
            $this->assertSame(0, $job->closed, 'closing after assignment would terminate the launcher itself');
            $this->assertFalse($job->isProtected());
        }
    }

    public function test_kernel_exceptions_refuse_startup(): void
    {
        $this->requireWindows();
        foreach (['createJob', 'setKillOnClose', 'limitFlags', 'assignCurrentProcess'] as $step) {
            $job = $this->job([$step => new RuntimeException('kernel failure with detail')]);

            $this->assertSame(['job_object_failed'], $job->protectCurrentProcess(), $step);
            $this->assertFalse($job->isProtected(), $step);
        }
    }

    public function test_child_membership_is_checked_only_against_an_active_job(): void
    {
        $this->requireWindows();
        $unprotected = $this->job();
        $this->assertFalse($unprotected->processInJob(4242), 'no job yet');

        $job = $this->job();
        $job->protectCurrentProcess();
        $this->assertTrue($job->processInJob(4242));
        $this->assertFalse($job->processInJob(null));
        $this->assertFalse($job->processInJob(0));

        foreach ([false, null, new RuntimeException('query failed')] as $result) {
            $outside = $this->job(['processIsInJob' => $result]);
            $outside->protectCurrentProcess();
            $this->assertFalse($outside->processInJob(4242));
        }
    }

    public function test_the_declarations_use_x64_layouts_and_no_breakaway(): void
    {
        $declarations = UatJobObject::declarations();

        foreach (['CreateJobObjectW', 'SetInformationJobObject', 'QueryInformationJobObject', 'AssignProcessToJobObject', 'IsProcessInJob', 'SetHandleInformation', 'GetHandleInformation', 'JOBOBJECT_EXTENDED_LIMIT_INFORMATION', 'uintptr_t Affinity', 'size_t MinimumWorkingSetSize'] as $expected) {
            $this->assertStringContainsString($expected, $declarations);
        }
        foreach (['DuplicateHandle', 'TerminateJobObject', 'CreateProcess', 'BREAKAWAY'] as $absent) {
            $this->assertStringNotContainsString($absent, $declarations);
        }
        $this->assertSame(0x2000, UatJobObject::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE);
    }
}

/**
 * Job Object double: each kernel seam returns (or throws) a scripted result
 * and is recorded.
 */
class ScriptedJobObject extends UatJobObject
{
    /** @var list<string> */
    public array $calls = [];

    public int $closed = 0;

    /**
     * @param  array<string, mixed>  $results
     */
    public function __construct(private array $results) {}

    private function result(string $step): mixed
    {
        $this->calls[] = $step;
        $result = $this->results[$step];
        if ($result instanceof RuntimeException) {
            throw $result;
        }

        return $result;
    }

    protected function ffiAvailable(): bool
    {
        return $this->result('ffiAvailable');
    }

    protected function createJob(): mixed
    {
        return $this->result('createJob');
    }

    protected function setKillOnClose(mixed $job): bool
    {
        return $this->result('setKillOnClose');
    }

    protected function limitFlags(mixed $job): ?int
    {
        return $this->result('limitFlags');
    }

    protected function clearInheritable(mixed $job): bool
    {
        return $this->result('clearInheritable');
    }

    protected function isInheritable(mixed $job): ?bool
    {
        return $this->result('isInheritable');
    }

    protected function assignCurrentProcess(mixed $job): bool
    {
        return $this->result('assignCurrentProcess');
    }

    protected function currentProcessInJob(mixed $job): ?bool
    {
        return $this->result('currentProcessInJob');
    }

    protected function processIsInJob(mixed $job, int $pid): ?bool
    {
        return $this->result('processIsInJob');
    }

    protected function closeHandle(mixed $handle): void
    {
        $this->closed++;
    }
}
