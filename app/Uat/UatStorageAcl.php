<?php

namespace App\Uat;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * PAY-M1c-T1D-2S (L2, L3): Windows identity and ACL verification of the UAT
 * storage directory, used by the launcher before serving and every 300 seconds
 * while serving (L4). It never changes a path or an ACL.
 *
 * One read-only Windows PowerShell probe reports, for the storage path, its
 * final path (GetFinalPathNameByHandle, which resolves SUBST drives,
 * junctions, symbolic links and 8.3 names), volume and file identity of every
 * ancestor of the storage path and of the repository, reparse attributes,
 * drive type and DOS device target, and for every entry of the storage tree
 * the owner, DACL state, protection flag and access entries as SIDs
 * (locale-independent). The policy below is pure; any probe failure or
 * missing fact is a refusal. Refusal codes never contain paths, account
 * names, SIDs or SDDL.
 *
 * PAY-M1c-T1D-2S-F1:
 * - F1: the script is sent on stdin to a short fixed PowerShell command
 *   (Symfony runs Windows commands through cmd.exe, limited to 8,191 chars).
 * - F2: null, empty, unverifiable and populated DACLs are told apart from the
 *   raw security descriptor; only a populated DACL of known entries passes.
 * - F3: the whole storage tree is inspected (bounded by MAX_ENTRIES), never
 *   descending into a reparse point.
 * - F4: every entry is read through one handle opened without following
 *   reparse points (identity, attributes and security descriptor together).
 *   An entry is skipped as deleted only when the open fails with
 *   ERROR_FILE_NOT_FOUND / ERROR_PATH_NOT_FOUND; any other failure, a missing
 *   required directory or a directory whose identity changed while it was
 *   enumerated fails the probe.
 * - F6: containment is refused in both directions by file identity.
 */
class UatStorageAcl
{
    public const SYSTEM_SID = 'S-1-5-18';

    public const ADMINISTRATORS_SID = 'S-1-5-32-544';

    /** Directories that must exist below the storage root (relative, forward slashes). */
    public const REQUIRED_DIRECTORIES = ['logs', 'framework', 'framework/sessions', 'framework/views', 'framework/cache'];

    /** More inspected entries than this, across the whole tree, cannot be verified. */
    public const MAX_ENTRIES = 5000;

    public const PROBE_TIMEOUT_SECONDS = 120;

    /** F1: fixed and short; the script itself arrives on stdin. */
    public const POWERSHELL_COMMAND = '$null = [ScriptBlock]::Create([Console]::In.ReadToEnd()).Invoke()';

    /** cmd.exe command-line limit (Symfony wraps every Windows command in cmd.exe /C). */
    public const CMD_LINE_LIMIT = 8191;

    private const DRIVE_FIXED = 3;

    private const ATTRIBUTE_REPARSE_POINT = 0x400;

    private const INVALID_ATTRIBUTES = 0xFFFFFFFF;

    /**
     * Probe and evaluate. The baseline is a hash of the security descriptors
     * of the storage root and the required directories, compared again by the
     * launcher monitor.
     *
     * @return array{refusals: list<string>, baseline: ?string}
     */
    public function check(string $storage, string $base): array
    {
        try {
            $probe = $this->inspect($storage, $base);
        } catch (Throwable) {
            $probe = null;
        }

        return self::evaluate($probe, $storage);
    }

    /**
     * Runs the read-only probe. Paths reach PowerShell only through the child
     * environment and the script only through stdin, never the command line.
     * Null on any failure.
     *
     * @return array<string, mixed>|null
     */
    public function inspect(string $storage, string $base): ?array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $process = $this->createProcess(self::probeCommand(), ['HRMS_UAT_ACL_STORAGE' => $storage, 'HRMS_UAT_ACL_BASE' => $base]);
        $process->setInput(self::probeScript());
        $process->run();
        if (! $process->isSuccessful()) {
            return null;
        }
        $decoded = json_decode(trim($process->getOutput()), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    public static function probeCommand(): array
    {
        $root = getenv('SystemRoot') ?: 'C:\\Windows';

        return [
            $root.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe',
            '-NoProfile', '-NonInteractive', '-Command', self::POWERSHELL_COMMAND,
        ];
    }

    /**
     * @param  array<string, string>  $environment
     */
    protected function createProcess(array $command, array $environment): Process
    {
        return new Process($command, null, $environment, null, self::PROBE_TIMEOUT_SECONDS);
    }

    /**
     * @param  array<string, mixed>|null  $probe
     * @return array{refusals: list<string>, baseline: ?string}
     */
    public static function evaluate(?array $probe, string $storage): array
    {
        if ($probe === null || ($probe['ok'] ?? null) !== true) {
            return ['refusals' => ['storage_identity_unverifiable'], 'baseline' => null];
        }
        $refusals = array_values(array_unique(array_merge(self::pathRefusals($probe, $storage), self::aclRefusals($probe))));
        $baseline = $refusals === [] ? self::baseline($probe) : null;
        if ($refusals === [] && $baseline === null) {
            $refusals = ['storage_acl_unverifiable'];
        }

        return ['refusals' => $refusals, 'baseline' => $baseline];
    }

    /**
     * L2 / F6: existing, canonical, local fixed-drive path, with no reparse
     * point anywhere in its ancestor chain, neither inside the repository nor
     * containing it.
     *
     * @param  array<string, mixed>  $probe
     * @return list<string>
     */
    public static function pathRefusals(array $probe, string $storage): array
    {
        $refusals = [];
        $add = function (bool $failed, string $code) use (&$refusals): void {
            if ($failed && ! in_array($code, $refusals, true)) {
                $refusals[] = $code;
            }
        };

        $supplied = rtrim(str_replace('/', '\\', $storage), '\\');
        $add(UatRuntimeGuard::unsafePathForm($storage) || preg_match('/^[A-Za-z]:\\\\[^\\\\]/', $supplied.'\\') !== 1, 'storage_identity_unverifiable');

        $add(($probe['drive_type'] ?? null) !== self::DRIVE_FIXED, 'storage_not_local');
        $device = $probe['dos_device'] ?? null;
        // A SUBST drive maps to \??\<path>; network redirectors are not local volumes.
        $add(! is_string($device) || stripos($device, '\\Device\\') !== 0
            || stripos($device, 'LanmanRedirector') !== false || stripos($device, '\\Device\\Mup') === 0, 'storage_not_local');

        $storageFinal = self::finalPath($probe['storage']['final'] ?? null);
        $baseFinal = self::finalPath($probe['base']['final'] ?? null);
        $add($storageFinal === null || $baseFinal === null, 'storage_identity_unverifiable');
        $add($storageFinal === 'unc' || $baseFinal === 'unc', 'storage_not_local');
        $add(is_string($storageFinal) && $storageFinal !== 'unc' && $storageFinal !== strtolower($supplied), 'storage_path_alias');

        $storageIdentity = $probe['storage']['identity'] ?? null;
        $baseIdentity = $probe['base']['identity'] ?? null;
        $add(! self::isIdentity($storageIdentity) || ! self::isIdentity($baseIdentity), 'storage_identity_unverifiable');

        // Storage inside the repository: the repository is the storage directory or one of its ancestors.
        $ancestors = self::listOf($probe['ancestors'] ?? null);
        $add($ancestors === [], 'storage_identity_unverifiable');
        foreach ($ancestors as $ancestor) {
            $attributes = is_array($ancestor) ? ($ancestor['attributes'] ?? null) : null;
            $identity = is_array($ancestor) ? ($ancestor['identity'] ?? null) : null;
            $add(! is_int($attributes) || $attributes < 0 || $attributes === self::INVALID_ATTRIBUTES, 'storage_identity_unverifiable');
            $add(! self::isIdentity($identity), 'storage_identity_unverifiable');
            $add(is_int($attributes) && $attributes !== self::INVALID_ATTRIBUTES && ($attributes & self::ATTRIBUTE_REPARSE_POINT) !== 0, 'storage_path_alias');
            $add(self::isIdentity($identity) && self::isIdentity($baseIdentity) && strcasecmp($identity, $baseIdentity) === 0, 'storage_not_isolated');
        }

        // F6, repository inside the storage: the storage directory is the repository or one of its ancestors.
        $baseAncestors = self::listOf($probe['base_ancestors'] ?? null);
        $add($baseAncestors === [], 'storage_identity_unverifiable');
        foreach ($baseAncestors as $ancestor) {
            $identity = is_array($ancestor) ? ($ancestor['identity'] ?? null) : null;
            $add(! self::isIdentity($identity), 'storage_identity_unverifiable');
            $add(self::isIdentity($identity) && self::isIdentity($storageIdentity) && strcasecmp($identity, $storageIdentity) === 0, 'storage_not_isolated');
        }

        if (is_string($storageFinal) && is_string($baseFinal) && $storageFinal !== 'unc' && $baseFinal !== 'unc') {
            $add($storageFinal === $baseFinal
                || str_starts_with($storageFinal.'\\', $baseFinal.'\\')
                || str_starts_with($baseFinal.'\\', $storageFinal.'\\'), 'storage_not_isolated');
        }

        return $refusals;
    }

    /**
     * L3 / F2 / F3: every entry of the tree has a populated DACL of known
     * entries naming only SYSTEM, Administrators and the current operator by
     * SID. The root is protected and carries only explicit entries; every
     * other entry inherits and carries no explicit entry. Owners must be
     * allowed. No entry is a reparse point.
     *
     * @param  array<string, mixed>  $probe
     * @return list<string>
     */
    public static function aclRefusals(array $probe): array
    {
        $refusals = [];
        $add = function (bool $failed, string $code) use (&$refusals): void {
            if ($failed && ! in_array($code, $refusals, true)) {
                $refusals[] = $code;
            }
        };

        $operator = $probe['operator_sid'] ?? null;
        if (! is_string($operator) || preg_match('/^S-1-5-21-\d+-\d+-\d+-\d+$/D', $operator) !== 1) {
            return ['storage_acl_unverifiable'];
        }
        $allowed = [self::SYSTEM_SID, self::ADMINISTRATORS_SID, $operator];
        $add(($probe['truncated'] ?? true) !== false, 'storage_acl_unverifiable');
        $add(! is_int($probe['vanished'] ?? null) || $probe['vanished'] < 0, 'storage_acl_unverifiable');

        $entries = [];
        foreach (self::listOf($probe['entries'] ?? null) as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null) || isset($entries[$entry['path']])) {
                return ['storage_acl_unverifiable'];
            }
            $entries[$entry['path']] = $entry;
        }
        $add(count($entries) > self::MAX_ENTRIES, 'storage_acl_unverifiable');
        foreach (array_merge([''], self::REQUIRED_DIRECTORIES) as $required) {
            $add(! isset($entries[$required]) || ($entries[$required]['directory'] ?? null) !== true, 'storage_acl_unverifiable');
        }

        foreach ($entries as $path => $entry) {
            $root = $path === '';
            $add(! self::isIdentity($entry['identity'] ?? null), 'storage_acl_unverifiable');
            $add(! is_string($entry['owner'] ?? null) || ! in_array($entry['owner'], $allowed, true), 'storage_not_restricted');
            $add(($entry['reparse'] ?? true) !== false, 'storage_path_alias');
            $add(! is_bool($entry['protected'] ?? null), 'storage_acl_unverifiable');
            $add($root && ($entry['protected'] ?? null) !== true, 'storage_not_restricted');
            $add(! $root && ($entry['protected'] ?? null) !== false, 'storage_not_restricted');

            // F2: an empty access-rule list never stands for a safe DACL.
            $dacl = $entry['dacl'] ?? null;
            $add($dacl === 'null' || $dacl === 'empty', 'storage_not_restricted');
            $add(! in_array($dacl, ['null', 'empty', 'present'], true), 'storage_acl_unverifiable');
            $add(($entry['unknown_aces'] ?? null) !== 0, 'storage_acl_unverifiable');
            $rules = self::listOf($entry['rules'] ?? null);
            $add($dacl === 'present' && $rules === [], 'storage_acl_unverifiable');
            foreach ($rules as $rule) {
                if (! is_array($rule) || ! is_string($rule['sid'] ?? null) || ! is_bool($rule['inherited'] ?? null)
                    || ! in_array($rule['type'] ?? null, ['Allow', 'Deny'], true)) {
                    $add(true, 'storage_acl_unverifiable');

                    continue;
                }
                $add(! in_array($rule['sid'], $allowed, true), 'storage_not_restricted');
                $add($root && $rule['inherited'] === true, 'storage_not_restricted');
                $add(! $root && $rule['inherited'] !== true, 'storage_not_restricted');
            }
        }

        return $refusals;
    }

    /**
     * Hash of the SDDL of the storage root and the required directories only.
     * Runtime files and runtime-created folders (sessions, logs, cache data)
     * appear and disappear, so they are re-validated by the policy at every
     * check instead of being part of the baseline.
     *
     * @param  array<string, mixed>  $probe
     */
    public static function baseline(array $probe): ?string
    {
        $fixed = array_merge([''], self::REQUIRED_DIRECTORIES);
        $lines = [];
        foreach (self::listOf($probe['entries'] ?? null) as $entry) {
            if (! is_array($entry) || ! in_array($entry['path'] ?? null, $fixed, true)) {
                continue;
            }
            if (($entry['directory'] ?? null) !== true || ! is_string($entry['sddl'] ?? null) || $entry['sddl'] === '') {
                return null;
            }
            $lines[$entry['path']] = $entry['path']."\n".$entry['sddl'];
        }
        if (count($lines) !== count($fixed)) {
            return null;
        }
        ksort($lines);

        return hash('sha256', implode("\n\n", $lines));
    }

    private static function isIdentity(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9A-Fa-f]{8}:[0-9A-Fa-f]{16}$/D', $value) === 1;
    }

    /**
     * Lower-cased final path without the \\?\ prefix, 'unc' for a network
     * path, or null when unknown.
     */
    private static function finalPath(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        if (str_starts_with($path, '\\\\?\\')) {
            $path = substr($path, 4);
        }
        if (stripos($path, 'UNC\\') === 0 || str_starts_with($path, '\\\\')) {
            return 'unc';
        }

        return rtrim(strtolower($path), '\\');
    }

    /**
     * PowerShell 5.1 serialises a single-element array as an object.
     *
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_is_list($value) ? $value : [$value];
    }

    /**
     * Read-only Windows PowerShell 5.1 probe, delivered on stdin (ASCII only).
     * It writes one JSON object to stdout and never prints exception details;
     * any error writes {"ok":false}.
     */
    public static function probeScript(): string
    {
        $required = "'".implode("','", self::REQUIRED_DIRECTORIES)."'";
        $max = self::MAX_ENTRIES;

        return <<<PS
\$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [Text.Encoding]::UTF8
try {
    Add-Type -Language CSharp -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32.SafeHandles;
public static class HrmsUatPathProbe {
    [StructLayout(LayoutKind.Sequential, Pack = 4)]
    struct Info { public uint Attributes; public long Created, Accessed, Written; public uint VolumeSerial, SizeHigh, SizeLow, Links, IndexHigh, IndexLow; }
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern uint GetFinalPathNameByHandleW(SafeFileHandle handle, StringBuilder path, uint length, uint flags);
    [DllImport("kernel32.dll", SetLastError = true)]
    static extern bool GetFileInformationByHandle(SafeFileHandle handle, out Info info);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern uint QueryDosDeviceW(string device, StringBuilder target, uint length);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode)]
    public static extern uint GetDriveTypeW(string root);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern uint GetFileAttributesW(string name);
    [DllImport("advapi32.dll", SetLastError = true)]
    static extern uint GetSecurityInfo(SafeFileHandle handle, int objectType, uint information, out IntPtr owner, out IntPtr group, out IntPtr dacl, out IntPtr sacl, out IntPtr descriptor);
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    static extern bool ConvertSecurityDescriptorToStringSecurityDescriptorW(IntPtr descriptor, uint revision, uint information, out IntPtr text, out uint length);
    [DllImport("kernel32.dll")]
    static extern IntPtr LocalFree(IntPtr memory);
    static string Id(Info info) { return info.VolumeSerial.ToString("X8") + ":" + info.IndexHigh.ToString("X8") + info.IndexLow.ToString("X8"); }
    // Follows reparse points: the final path and identity of what the path resolves to.
    public static string[] Identity(string path) {
        using (SafeFileHandle handle = CreateFileW(path, 0x80, 7, IntPtr.Zero, 3, 0x02000000, IntPtr.Zero)) {
            if (handle.IsInvalid) { return null; }
            StringBuilder final = new StringBuilder(32768);
            uint length = GetFinalPathNameByHandleW(handle, final, (uint) final.Capacity, 0);
            Info info;
            if (length == 0 || length >= final.Capacity || !GetFileInformationByHandle(handle, out info)) { return null; }
            return new string[] { final.ToString(), Id(info) };
        }
    }
    // Does not follow reparse points: identity, attributes and owner+DACL SDDL read through one handle.
    // status: ok | missing (ERROR_FILE_NOT_FOUND / ERROR_PATH_NOT_FOUND only) | error
    public static string[] Snapshot(string path) {
        using (SafeFileHandle handle = CreateFileW(path, 0x00020080, 7, IntPtr.Zero, 3, 0x02000000 | 0x00200000, IntPtr.Zero)) {
            if (handle.IsInvalid) {
                int error = Marshal.GetLastWin32Error();
                return new string[] { (error == 2 || error == 3) ? "missing" : "error", null, null, null };
            }
            Info info;
            if (!GetFileInformationByHandle(handle, out info)) { return new string[] { "error", null, null, null }; }
            IntPtr owner, group, dacl, sacl, descriptor;
            if (GetSecurityInfo(handle, 1, 0x1 | 0x4, out owner, out group, out dacl, out sacl, out descriptor) != 0) { return new string[] { "error", null, null, null }; }
            try {
                IntPtr text; uint length;
                if (!ConvertSecurityDescriptorToStringSecurityDescriptorW(descriptor, 1, 0x1 | 0x4, out text, out length)) { return new string[] { "error", null, null, null }; }
                try { return new string[] { "ok", Id(info), info.Attributes.ToString(), Marshal.PtrToStringUni(text) }; }
                finally { LocalFree(text); }
            } finally { LocalFree(descriptor); }
        }
    }
    // True only when the path is positively absent.
    public static bool Missing(string path) {
        if (GetFileAttributesW(path) != 0xFFFFFFFF) { return false; }
        int error = Marshal.GetLastWin32Error();
        return error == 2 || error == 3;
    }
    public static string DosDevice(string drive) {
        StringBuilder target = new StringBuilder(4096);
        return QueryDosDeviceW(drive, target, (uint) target.Capacity) == 0 ? null : target.ToString();
    }
}
'@
    \$storage = \$env:HRMS_UAT_ACL_STORAGE
    \$base = \$env:HRMS_UAT_ACL_BASE
    if ([string]::IsNullOrEmpty(\$storage) -or [string]::IsNullOrEmpty(\$base)) { throw 'missing' }
    \$required = @($required)
    \$state = @{ vanished = 0; truncated = \$false }
    \$entries = New-Object System.Collections.ArrayList
    function Get-HrmsIdentity([string] \$path) {
        \$found = [HrmsUatPathProbe]::Identity(\$path)
        if (\$found -eq \$null) { return @{ final = \$null; identity = \$null } }
        return @{ final = \$found[0]; identity = \$found[1] }
    }
    function Get-HrmsAncestors([string] \$path) {
        \$list = New-Object System.Collections.ArrayList
        \$current = \$path
        while (-not [string]::IsNullOrEmpty(\$current)) {
            \$found = Get-HrmsIdentity \$current
            [void] \$list.Add(@{ attributes = [int64] [HrmsUatPathProbe]::GetFileAttributesW(\$current); identity = \$found.identity })
            \$parent = [IO.Path]::GetDirectoryName(\$current)
            if (\$parent -eq \$current) { break }
            \$current = \$parent
        }
        return ,\$list
    }
    function Read-HrmsEntry([string] \$relative, [string] \$full, [bool] \$isRequired) {
        \$snap = [HrmsUatPathProbe]::Snapshot(\$full)
        if (\$snap[0] -eq 'missing' -and -not \$isRequired) { \$state['vanished'] = \$state['vanished'] + 1; return \$null }
        if (\$snap[0] -ne 'ok') { throw 'inspect' }
        \$attributes = [int64] \$snap[2]
        \$descriptor = New-Object Security.AccessControl.RawSecurityDescriptor(\$snap[3])
        \$rules = New-Object System.Collections.ArrayList
        \$unknown = 0
        if (\$descriptor.DiscretionaryAcl -eq \$null) { \$dacl = 'null' }
        elseif (\$descriptor.DiscretionaryAcl.Count -eq 0) { \$dacl = 'empty' }
        else {
            \$dacl = 'present'
            foreach (\$ace in \$descriptor.DiscretionaryAcl) {
                if (\$ace -is [Security.AccessControl.CommonAce]) {
                    \$type = 'Other'
                    if (\$ace.AceQualifier -eq [Security.AccessControl.AceQualifier]::AccessAllowed) { \$type = 'Allow' }
                    if (\$ace.AceQualifier -eq [Security.AccessControl.AceQualifier]::AccessDenied) { \$type = 'Deny' }
                    [void] \$rules.Add(@{ sid = \$ace.SecurityIdentifier.Value; type = \$type; inherited = [bool] \$ace.IsInherited; rights = [int64] \$ace.AccessMask })
                } else { \$unknown++ }
            }
        }
        \$directory = (\$attributes -band 0x10) -ne 0
        \$entry = @{
            path = \$relative; directory = \$directory; identity = \$snap[1]
            reparse = (\$attributes -band 0x400) -ne 0
            owner = \$(if (\$descriptor.Owner -ne \$null) { \$descriptor.Owner.Value } else { \$null })
            protected = (\$descriptor.ControlFlags -band [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected) -ne 0
            dacl = \$dacl; unknown_aces = \$unknown; rules = \$rules
            sddl = \$(if (\$directory) { \$snap[3] } else { \$null })
        }
        [void] \$entries.Add(\$entry)
        return \$entry
    }
    \$queue = New-Object System.Collections.Queue
    \$root = Read-HrmsEntry '' \$storage \$true
    if (\$root.directory -and -not \$root.reparse) { \$queue.Enqueue(@('', \$storage, \$root.identity)) }
    while (\$queue.Count -gt 0 -and -not \$state['truncated']) {
        \$item = \$queue.Dequeue()
        \$relative = \$item[0]
        \$isRequired = (\$relative -eq '') -or (\$required -contains \$relative)
        try { \$names = [IO.Directory]::GetFileSystemEntries(\$item[1]) }
        catch {
            if (-not \$isRequired -and [HrmsUatPathProbe]::Missing(\$item[1])) { \$state['vanished'] = \$state['vanished'] + 1; continue }
            throw 'enumerate'
        }
        # The directory must still be the one that was inspected (no replacement during enumeration).
        \$again = [HrmsUatPathProbe]::Snapshot(\$item[1])
        if (\$again[0] -eq 'missing' -and -not \$isRequired) { \$state['vanished'] = \$state['vanished'] + 1; continue }
        if (\$again[0] -ne 'ok' -or \$again[1] -ne \$item[2]) { throw 'replaced' }
        foreach (\$childFull in \$names) {
            if (\$entries.Count -ge $max) { \$state['truncated'] = \$true; break }
            \$name = [IO.Path]::GetFileName(\$childFull)
            \$childRelative = \$(if (\$relative -eq '') { \$name } else { \$relative + '/' + \$name })
            \$child = Read-HrmsEntry \$childRelative \$childFull (\$required -contains \$childRelative)
            if (\$child -ne \$null -and \$child.directory -and -not \$child.reparse) { \$queue.Enqueue(@(\$childRelative, \$childFull, \$child.identity)) }
        }
    }
    \$driveRoot = [IO.Path]::GetPathRoot(\$storage)
    \$result = @{
        ok = \$true
        operator_sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
        storage = (Get-HrmsIdentity \$storage)
        base = (Get-HrmsIdentity \$base)
        drive_type = [int] [HrmsUatPathProbe]::GetDriveTypeW(\$driveRoot)
        dos_device = [HrmsUatPathProbe]::DosDevice(\$driveRoot.TrimEnd('\\'))
        ancestors = (Get-HrmsAncestors \$storage)
        base_ancestors = (Get-HrmsAncestors \$base)
        entries = \$entries
        truncated = \$state['truncated']
        vanished = \$state['vanished']
    }
    [Console]::Out.Write((ConvertTo-Json -InputObject \$result -Depth 6 -Compress))
} catch {
    [Console]::Out.Write('{"ok":false}')
}
PS;
    }
}
