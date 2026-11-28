<?php

namespace App\Uat;

use FFI;
use Throwable;

/**
 * PAY-M1c-T1D-2S-F1 (F5): Windows Job Object protection for the UAT launcher.
 *
 * Before any serving child is created, the launcher process itself is placed
 * in a new, unnamed Job Object whose only limit is
 * JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE (no breakaway flags). Children created
 * afterwards (Symfony's cmd.exe wrapper and the php -S server it starts)
 * become members automatically, so there is no assignment race. The only job
 * handle lives in the launcher, is non-inheritable and is never closed while
 * the launcher runs: when the launcher ends for any reason, including forced
 * termination, Windows closes that last handle and terminates every process
 * still in the job.
 *
 * FFI is needed in the launcher process only, enabled on its command line:
 *   php -d extension=ffi -d ffi.enable=true artisan hrms:serve-uat-database
 * The serving child is started with -d ffi.enable=false. php.ini is not
 * changed. Any unavailability, configuration, verification or assignment
 * failure is a refusal; nothing is weakened.
 */
class UatJobObject
{
    public const JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE = 0x2000;

    public const JOB_OBJECT_LIMIT_BREAKAWAY_OK = 0x800;

    public const JOB_OBJECT_LIMIT_SILENT_BREAKAWAY_OK = 0x1000;

    private const JOB_OBJECT_EXTENDED_LIMIT_INFORMATION = 9;

    private const HANDLE_FLAG_INHERIT = 0x1;

    private const PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** Keeps the job handle reachable for the life of the launcher process. */
    private static mixed $retained = null;

    private mixed $job = null;

    private ?FFI $kernel = null;

    /**
     * Creates, configures and verifies the job, then assigns the current
     * process. Returns refusal codes; [] when the launcher is protected.
     *
     * @return list<string>
     */
    public function protectCurrentProcess(): array
    {
        if ($this->job !== null) {
            return [];
        }
        if (PHP_OS_FAMILY !== 'Windows' || PHP_INT_SIZE !== 8) {
            return ['job_object_unavailable'];
        }
        try {
            if (! $this->ffiAvailable()) {
                return ['job_object_unavailable'];
            }
            $job = $this->createJob();
            if ($job === null) {
                return ['job_object_failed'];
            }
            $assigned = false;
            try {
                if (! $this->setKillOnClose($job)
                    || ! $this->clearInheritable($job)
                    || $this->isInheritable($job) !== false
                    || $this->limitFlags($job) !== self::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE) {
                    return ['job_object_failed'];
                }
                if (! $this->assignCurrentProcess($job)) {
                    return ['job_object_assignment_failed'];
                }
                $assigned = true;
                self::$retained = $job;
                if ($this->currentProcessInJob($job) !== true) {
                    return ['job_object_assignment_failed'];
                }
            } finally {
                // Closing is safe only while this process is not a member of the job.
                if (! $assigned) {
                    $this->closeHandle($job);
                }
            }
            $this->job = $job;

            return [];
        } catch (Throwable) {
            return ['job_object_failed'];
        }
    }

    public function isProtected(): bool
    {
        return $this->job !== null;
    }

    /**
     * True only when the given process is a member of this launcher's job.
     */
    public function processInJob(?int $pid): bool
    {
        if ($this->job === null || $pid === null || $pid <= 0) {
            return false;
        }
        try {
            return $this->processIsInJob($this->job, $pid) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The kernel32 declarations used (x64 layouts).
     */
    public static function declarations(): string
    {
        return <<<'C'
typedef void* HANDLE;
typedef struct {
    int64_t PerProcessUserTimeLimit;
    int64_t PerJobUserTimeLimit;
    uint32_t LimitFlags;
    size_t MinimumWorkingSetSize;
    size_t MaximumWorkingSetSize;
    uint32_t ActiveProcessLimit;
    uintptr_t Affinity;
    uint32_t PriorityClass;
    uint32_t SchedulingClass;
} JOBOBJECT_BASIC_LIMIT_INFORMATION;
typedef struct {
    uint64_t ReadOperationCount;
    uint64_t WriteOperationCount;
    uint64_t OtherOperationCount;
    uint64_t ReadTransferCount;
    uint64_t WriteTransferCount;
    uint64_t OtherTransferCount;
} IO_COUNTERS;
typedef struct {
    JOBOBJECT_BASIC_LIMIT_INFORMATION BasicLimitInformation;
    IO_COUNTERS IoInfo;
    size_t ProcessMemoryLimit;
    size_t JobMemoryLimit;
    size_t PeakProcessMemoryUsed;
    size_t PeakJobMemoryUsed;
} JOBOBJECT_EXTENDED_LIMIT_INFORMATION;
HANDLE CreateJobObjectW(void* attributes, void* name);
int SetInformationJobObject(HANDLE job, int informationClass, void* information, uint32_t length);
int QueryInformationJobObject(HANDLE job, int informationClass, void* information, uint32_t length, uint32_t* returned);
int AssignProcessToJobObject(HANDLE job, HANDLE process);
int IsProcessInJob(HANDLE process, HANDLE job, int* result);
HANDLE GetCurrentProcess(void);
HANDLE OpenProcess(uint32_t access, int inherit, uint32_t pid);
int SetHandleInformation(HANDLE handle, uint32_t mask, uint32_t flags);
int GetHandleInformation(HANDLE handle, uint32_t* flags);
int CloseHandle(HANDLE handle);
C;
    }

    // Kernel seams: each wraps one Win32 call so tests can replace them.

    protected function ffiAvailable(): bool
    {
        if (! extension_loaded('ffi') || ! class_exists(FFI::class)) {
            return false;
        }
        $enabled = strtolower((string) ini_get('ffi.enable'));

        return in_array($enabled, ['1', 'true', 'on'], true) || ($enabled === 'preload' && PHP_SAPI === 'cli');
    }

    protected function createJob(): mixed
    {
        // NULL attributes: default security and a non-inheritable handle; NULL name: no other process can open it by name.
        $job = $this->kernel()->CreateJobObjectW(null, null);

        return $job === null || FFI::isNull($job) ? null : $job;
    }

    protected function setKillOnClose(mixed $job): bool
    {
        $kernel = $this->kernel();
        $information = $kernel->new('JOBOBJECT_EXTENDED_LIMIT_INFORMATION');
        $information->BasicLimitInformation->LimitFlags = self::JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;

        return $kernel->SetInformationJobObject($job, self::JOB_OBJECT_EXTENDED_LIMIT_INFORMATION, FFI::addr($information), FFI::sizeof($information)) !== 0;
    }

    protected function limitFlags(mixed $job): ?int
    {
        $kernel = $this->kernel();
        $information = $kernel->new('JOBOBJECT_EXTENDED_LIMIT_INFORMATION');
        $returned = $kernel->new('uint32_t');
        if ($kernel->QueryInformationJobObject($job, self::JOB_OBJECT_EXTENDED_LIMIT_INFORMATION, FFI::addr($information), FFI::sizeof($information), FFI::addr($returned)) === 0) {
            return null;
        }

        return (int) $information->BasicLimitInformation->LimitFlags;
    }

    protected function clearInheritable(mixed $job): bool
    {
        return $this->kernel()->SetHandleInformation($job, self::HANDLE_FLAG_INHERIT, 0) !== 0;
    }

    protected function isInheritable(mixed $job): ?bool
    {
        $kernel = $this->kernel();
        $flags = $kernel->new('uint32_t');
        if ($kernel->GetHandleInformation($job, FFI::addr($flags)) === 0) {
            return null;
        }

        return ($flags->cdata & self::HANDLE_FLAG_INHERIT) !== 0;
    }

    protected function assignCurrentProcess(mixed $job): bool
    {
        $kernel = $this->kernel();

        return $kernel->AssignProcessToJobObject($job, $kernel->GetCurrentProcess()) !== 0;
    }

    protected function currentProcessInJob(mixed $job): ?bool
    {
        $kernel = $this->kernel();
        $result = $kernel->new('int');
        if ($kernel->IsProcessInJob($kernel->GetCurrentProcess(), $job, FFI::addr($result)) === 0) {
            return null;
        }

        return $result->cdata !== 0;
    }

    protected function processIsInJob(mixed $job, int $pid): ?bool
    {
        $kernel = $this->kernel();
        $process = $kernel->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);
        if ($process === null || FFI::isNull($process)) {
            return null;
        }
        try {
            $result = $kernel->new('int');
            if ($kernel->IsProcessInJob($process, $job, FFI::addr($result)) === 0) {
                return null;
            }

            return $result->cdata !== 0;
        } finally {
            $kernel->CloseHandle($process);
        }
    }

    protected function closeHandle(mixed $handle): void
    {
        $this->kernel()->CloseHandle($handle);
    }

    private function kernel(): FFI
    {
        return $this->kernel ??= FFI::cdef(self::declarations(), 'kernel32.dll');
    }
}
