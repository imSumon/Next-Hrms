<?php

namespace Tests\Unit;

use App\Uat\UatStorageAcl;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * PAY-M1c-T1D-2S / T1D-2S-F1 (L2, L3, F1-F4, F6): storage identity and
 * SID-based ACL policy, driven by captured probe fixtures. No PowerShell
 * probe, ACL change, filesystem write, database or network access happens
 * here.
 */
class UatStorageAclTest extends TestCase
{
    private const STORAGE = 'D:\\uat-runtime\\storage';

    private const OPERATOR = 'S-1-5-21-1111111111-2222222222-3333333333-1001';

    private const USERS = 'S-1-5-32-545';

    private const AUTHENTICATED_USERS = 'S-1-5-11';

    private const EVERYONE = 'S-1-1-0';

    private const CREATOR_OWNER = 'S-1-3-0';

    private const UNKNOWN = 'S-1-5-21-9999999999-8888888888-7777777777-500';

    private const STORAGE_ID = '1A2B3C4D:0000000000000100';

    private const BASE_ID = '1A2B3C4D:0000000000000900';

    /**
     * @return list<array<string, mixed>>
     */
    private function rules(bool $inherited, array $extra = []): array
    {
        $rules = [];
        foreach ([UatStorageAcl::SYSTEM_SID, UatStorageAcl::ADMINISTRATORS_SID, self::OPERATOR] as $sid) {
            $rules[] = ['sid' => $sid, 'type' => 'Allow', 'inherited' => $inherited, 'rights' => 2032127];
        }

        return array_merge($rules, $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $path, bool $directory, array $overrides = []): array
    {
        $root = $path === '';

        return array_replace([
            'path' => $path,
            'directory' => $directory,
            'identity' => $root ? self::STORAGE_ID : sprintf('1A2B3C4D:%016X', crc32($path)),
            'owner' => self::OPERATOR,
            'protected' => $root,
            'reparse' => false,
            'dacl' => 'present',
            'unknown_aces' => 0,
            'sddl' => $directory ? 'O:'.self::OPERATOR.'D:'.($root ? 'P' : 'AI').'(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;'.self::OPERATOR.')' : null,
            'rules' => $this->rules(! $root),
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function probe(): array
    {
        $entries = [$this->entry('', true)];
        foreach (UatStorageAcl::REQUIRED_DIRECTORIES as $directory) {
            $entries[] = $this->entry($directory, true);
        }
        $entries[] = $this->entry('logs/laravel.log', false);
        $entries[] = $this->entry('framework/sessions/sessionfile0001', false);
        $entries[] = $this->entry('framework/cache/data', true);
        $entries[] = $this->entry('framework/cache/data/ab', true);
        $entries[] = $this->entry('framework/cache/data/ab/cd', true);
        $entries[] = $this->entry('framework/cache/data/ab/cd/cachedvalue', false);

        return [
            'ok' => true,
            'operator_sid' => self::OPERATOR,
            'storage' => ['final' => '\\\\?\\D:\\uat-runtime\\storage', 'identity' => self::STORAGE_ID],
            'base' => ['final' => '\\\\?\\D:\\Project -All\\Proedge HRMS\\next-hrms', 'identity' => self::BASE_ID],
            'drive_type' => 3,
            'dos_device' => '\\Device\\HarddiskVolume3',
            'ancestors' => [
                ['attributes' => 16, 'identity' => self::STORAGE_ID],
                ['attributes' => 16, 'identity' => '1A2B3C4D:0000000000000050'],
                ['attributes' => 22, 'identity' => '1A2B3C4D:0000000000000005'],
            ],
            'base_ancestors' => [
                ['attributes' => 16, 'identity' => self::BASE_ID],
                ['attributes' => 16, 'identity' => '1A2B3C4D:0000000000000800'],
                ['attributes' => 16, 'identity' => '1A2B3C4D:0000000000000700'],
                ['attributes' => 22, 'identity' => '1A2B3C4D:0000000000000005'],
            ],
            'entries' => $entries,
            'truncated' => false,
            'vanished' => 0,
        ];
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     * @return list<string>
     */
    private function refusalsAfter(callable $change, string $storage = self::STORAGE): array
    {
        return UatStorageAcl::evaluate($change($this->probe()), $storage)['refusals'];
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function changeEntry(array $probe, string $path, callable $change): array
    {
        foreach ($probe['entries'] as $index => $entry) {
            if ($entry['path'] === $path) {
                $probe['entries'][$index] = $change($entry);
            }
        }

        return $probe;
    }

    public function test_a_restricted_canonical_local_storage_directory_is_accepted(): void
    {
        $result = UatStorageAcl::evaluate($this->probe(), self::STORAGE);

        $this->assertSame([], $result['refusals']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $result['baseline']);
        $this->assertSame([], UatStorageAcl::evaluate($this->probe(), 'D:/uat-runtime/storage/')['refusals'], 'slashes and a trailing separator are equivalent');
    }

    public function test_a_failed_or_missing_probe_is_refused(): void
    {
        $this->assertSame(['storage_identity_unverifiable'], UatStorageAcl::evaluate(null, self::STORAGE)['refusals']);
        $this->assertSame(['storage_identity_unverifiable'], UatStorageAcl::evaluate(['ok' => false], self::STORAGE)['refusals']);
        $this->assertNull(UatStorageAcl::evaluate(null, self::STORAGE)['baseline']);
    }

    public function test_windows_path_aliases_are_refused(): void
    {
        $cases = [
            'junction or symbolic link resolved elsewhere' => [fn ($p) => array_replace_recursive($p, ['storage' => ['final' => '\\\\?\\E:\\elsewhere\\storage']]), 'storage_path_alias'],
            'SUBST drive resolved to its real path' => [fn ($p) => array_replace_recursive($p, ['storage' => ['final' => '\\\\?\\C:\\real\\uat-runtime\\storage']]), 'storage_path_alias'],
            '8.3 short name' => [fn ($p) => $p, 'storage_path_alias', 'D:\\UAT-RU~1\\storage'],
            'reparse point in the ancestor chain' => [fn ($p) => array_replace_recursive($p, ['ancestors' => [1 => ['attributes' => 0x410]]]), 'storage_path_alias'],
            'reparse point on the storage root' => [fn ($p) => array_replace_recursive($p, ['ancestors' => [0 => ['attributes' => 0x410]]]), 'storage_path_alias'],
            'SUBST drive device' => [fn ($p) => array_replace($p, ['dos_device' => '\\??\\C:\\real']), 'storage_not_local'],
            'network drive type' => [fn ($p) => array_replace($p, ['drive_type' => 4]), 'storage_not_local'],
            'removable drive type' => [fn ($p) => array_replace($p, ['drive_type' => 2]), 'storage_not_local'],
            'network redirector device' => [fn ($p) => array_replace($p, ['dos_device' => '\\Device\\LanmanRedirector\\;Z:000\\server\\share']), 'storage_not_local'],
            'UNC final path' => [fn ($p) => array_replace_recursive($p, ['storage' => ['final' => '\\\\?\\UNC\\server\\share\\storage']]), 'storage_not_local'],
        ];
        foreach ($cases as $label => $case) {
            $this->assertContains($case[1], $this->refusalsAfter($case[0], $case[2] ?? self::STORAGE), $label);
        }
    }

    public function test_unsafe_supplied_path_forms_are_refused(): void
    {
        foreach (['\\\\server\\share\\storage', '//server/share/storage', '\\\\?\\D:\\uat-runtime\\storage', '\\\\.\\D:\\uat-runtime\\storage', 'D:\\', 'uat-runtime\\storage'] as $path) {
            $this->assertContains('storage_identity_unverifiable', UatStorageAcl::evaluate($this->probe(), $path)['refusals'], $path);
        }
    }

    public function test_unverifiable_path_identity_is_refused(): void
    {
        $cases = [
            'no storage final path' => fn ($p) => array_replace_recursive($p, ['storage' => ['final' => null]]),
            'no repository final path' => fn ($p) => array_replace_recursive($p, ['base' => ['final' => '']]),
            'no repository identity' => fn ($p) => array_replace_recursive($p, ['base' => ['identity' => null]]),
            'malformed storage identity' => fn ($p) => array_replace_recursive($p, ['storage' => ['identity' => 'not-an-identity']]),
            'ancestor attributes unreadable' => fn ($p) => array_replace_recursive($p, ['ancestors' => [1 => ['attributes' => 0xFFFFFFFF]]]),
            'ancestor identity unreadable' => fn ($p) => array_replace_recursive($p, ['ancestors' => [2 => ['identity' => null]]]),
            'no ancestors' => fn ($p) => array_replace($p, ['ancestors' => []]),
            'malformed ancestors' => fn ($p) => array_replace($p, ['ancestors' => 'x']),
            'no repository ancestors' => fn ($p) => array_replace($p, ['base_ancestors' => []]),
            'repository ancestor identity unreadable' => fn ($p) => array_replace_recursive($p, ['base_ancestors' => [2 => ['identity' => null]]]),
        ];
        foreach ($cases as $label => $change) {
            $this->assertContains('storage_identity_unverifiable', $this->refusalsAfter($change), $label);
        }
    }

    public function test_storage_inside_the_repository_is_refused(): void
    {
        $byIdentity = $this->refusalsAfter(fn ($p) => array_replace_recursive($p, ['ancestors' => [1 => ['identity' => strtolower(self::BASE_ID)]]]));
        $this->assertContains('storage_not_isolated', $byIdentity, 'an ancestor of the storage is the repository');

        $byFinalPath = $this->refusalsAfter(fn ($p) => array_replace_recursive($p, ['base' => ['final' => '\\\\?\\D:\\uat-runtime']]));
        $this->assertContains('storage_not_isolated', $byFinalPath);

        $same = $this->refusalsAfter(fn ($p) => array_replace_recursive($p, ['base' => ['final' => '\\\\?\\D:\\uat-runtime\\storage']]));
        $this->assertContains('storage_not_isolated', $same);
    }

    public function test_repository_inside_the_storage_is_refused(): void
    {
        $byIdentity = $this->refusalsAfter(fn ($p) => array_replace_recursive($p, ['base_ancestors' => [2 => ['identity' => self::STORAGE_ID]]]));
        $this->assertContains('storage_not_isolated', $byIdentity, 'an ancestor of the repository is the storage directory');

        $byFinalPath = $this->refusalsAfter(fn ($p) => array_replace_recursive($p, ['base' => ['final' => '\\\\?\\D:\\uat-runtime\\storage\\app\\next-hrms']]));
        $this->assertContains('storage_not_isolated', $byFinalPath);
    }

    public function test_unexpected_principals_are_refused_on_every_inspected_entry(): void
    {
        foreach (['', 'logs', 'framework/sessions', 'logs/laravel.log', 'framework/sessions/sessionfile0001', 'framework/cache/data/ab/cd', 'framework/cache/data/ab/cd/cachedvalue'] as $path) {
            foreach ([self::USERS, self::AUTHENTICATED_USERS, self::EVERYONE, self::CREATOR_OWNER, self::UNKNOWN] as $sid) {
                $refusals = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, function (array $entry) use ($sid): array {
                    $entry['rules'][] = ['sid' => $sid, 'type' => 'Allow', 'inherited' => $entry['path'] !== '', 'rights' => 1179817];

                    return $entry;
                }));
                $this->assertContains('storage_not_restricted', $refusals, $path.' '.$sid);
            }
        }
    }

    public function test_localized_account_names_are_never_accepted_in_place_of_sids(): void
    {
        $refusals = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, '', function (array $entry): array {
            $entry['rules'][0]['sid'] = 'NT AUTHORITY\\SYSTEM';

            return $entry;
        }));
        $this->assertContains('storage_not_restricted', $refusals);
    }

    public function test_ownership_must_be_an_allowed_principal(): void
    {
        foreach (['', 'framework/cache', 'logs/laravel.log', 'framework/cache/data/ab/cd/cachedvalue'] as $path) {
            foreach ([self::USERS, self::UNKNOWN, null] as $owner) {
                $refusals = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $entry) => array_replace($entry, ['owner' => $owner])));
                $this->assertContains('storage_not_restricted', $refusals, $path.' '.var_export($owner, true));
            }
        }
        foreach ([UatStorageAcl::SYSTEM_SID, UatStorageAcl::ADMINISTRATORS_SID] as $owner) {
            $this->assertSame([], $this->refusalsAfter(fn ($p) => $this->changeEntry($p, '', fn (array $entry) => array_replace($entry, ['owner' => $owner]))));
        }
    }

    public function test_inheritance_rules_are_enforced(): void
    {
        $cases = [
            'root inherits from its parent' => ['', fn (array $e) => array_replace($e, ['protected' => false])],
            'root carries an inherited entry' => ['', function (array $e): array {
                $e['rules'][0]['inherited'] = true;

                return $e;
            }],
            'subdirectory is protected' => ['framework/views', fn (array $e) => array_replace($e, ['protected' => true])],
            'subdirectory has an explicit entry' => ['framework/sessions', function (array $e): array {
                $e['rules'][2]['inherited'] = false;

                return $e;
            }],
            'nested cache directory has an explicit entry' => ['framework/cache/data/ab', function (array $e): array {
                $e['rules'][2]['inherited'] = false;

                return $e;
            }],
            'log file has an explicit entry' => ['logs/laravel.log', function (array $e): array {
                $e['rules'][1]['inherited'] = false;

                return $e;
            }],
            'session file is protected' => ['framework/sessions/sessionfile0001', fn (array $e) => array_replace($e, ['protected' => true])],
            'nested cache file is protected' => ['framework/cache/data/ab/cd/cachedvalue', fn (array $e) => array_replace($e, ['protected' => true])],
        ];
        foreach ($cases as $label => [$path, $change]) {
            $this->assertContains('storage_not_restricted', $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, $change)), $label);
        }
    }

    public function test_null_empty_and_unverifiable_dacls_are_refused(): void
    {
        foreach (['', 'logs', 'framework/sessions/sessionfile0001', 'framework/cache/data/ab/cd/cachedvalue'] as $path) {
            $null = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['dacl' => 'null', 'rules' => []])));
            $this->assertContains('storage_not_restricted', $null, 'null DACL '.$path);

            $empty = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['dacl' => 'empty', 'rules' => []])));
            $this->assertContains('storage_not_restricted', $empty, 'empty DACL '.$path);

            foreach (['unknown', null, true] as $state) {
                $unverifiable = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['dacl' => $state])));
                $this->assertContains('storage_acl_unverifiable', $unverifiable, 'DACL state '.var_export($state, true).' '.$path);
            }

            $noRules = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['rules' => []])));
            $this->assertContains('storage_acl_unverifiable', $noRules, 'populated DACL with no readable entries '.$path);

            $unknownAces = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['unknown_aces' => 1])));
            $this->assertContains('storage_acl_unverifiable', $unknownAces, 'object or callback entries '.$path);

            $missing = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, function (array $e): array {
                unset($e['dacl'], $e['unknown_aces']);

                return $e;
            }));
            $this->assertContains('storage_acl_unverifiable', $missing, 'DACL facts missing '.$path);
        }
    }

    public function test_reparse_points_anywhere_in_the_tree_are_refused(): void
    {
        foreach (['logs', 'framework/sessions/sessionfile0001', 'framework/cache/data/ab', 'framework/cache/data/ab/cd/cachedvalue'] as $path) {
            $this->assertContains('storage_path_alias', $this->refusalsAfter(fn ($p) => $this->changeEntry($p, $path, fn (array $e) => array_replace($e, ['reparse' => true]))), $path);
        }
    }

    public function test_incomplete_or_malformed_acl_facts_are_refused(): void
    {
        $cases = [
            'operator unknown' => fn ($p) => array_replace($p, ['operator_sid' => null]),
            'operator not a user SID' => fn ($p) => array_replace($p, ['operator_sid' => self::EVERYONE]),
            'entries truncated' => fn ($p) => array_replace($p, ['truncated' => true]),
            'truncation unknown' => function ($p) {
                unset($p['truncated']);

                return $p;
            },
            'vanished count unknown' => function ($p) {
                unset($p['vanished']);

                return $p;
            },
            'vanished count negative' => fn ($p) => array_replace($p, ['vanished' => -1]),
            'required directory missing' => fn ($p) => array_replace($p, ['entries' => array_values(array_filter($p['entries'], fn ($e) => $e['path'] !== 'framework/views'))]),
            'required directory is a file' => fn ($p) => $this->changeEntry($p, 'logs', fn (array $e) => array_replace($e, ['directory' => false])),
            'unknown rule type' => fn ($p) => $this->changeEntry($p, 'logs', function (array $e): array {
                $e['rules'][0]['type'] = 'Other';

                return $e;
            }),
            'protection flag unknown' => fn ($p) => $this->changeEntry($p, 'logs', fn (array $e) => array_replace($e, ['protected' => null])),
            'entry identity unknown' => fn ($p) => $this->changeEntry($p, 'framework/cache/data/ab', fn (array $e) => array_replace($e, ['identity' => null])),
            'entry without path' => fn ($p) => array_replace($p, ['entries' => array_merge($p['entries'], [['directory' => false]])]),
            'duplicate entry path' => fn ($p) => array_replace($p, ['entries' => array_merge($p['entries'], [$this->entry('logs/laravel.log', false)])]),
            'required directory SDDL missing' => fn ($p) => $this->changeEntry($p, 'framework', fn (array $e) => array_replace($e, ['sddl' => null])),
        ];
        foreach ($cases as $label => $change) {
            $refusals = $this->refusalsAfter($change);
            $this->assertNotSame([], $refusals, $label);
            $this->assertContains('storage_acl_unverifiable', $refusals, $label);
        }
    }

    public function test_the_entry_limit_covers_the_whole_tree_and_fails_closed(): void
    {
        $probe = $this->probe();
        for ($index = count($probe['entries']); $index <= UatStorageAcl::MAX_ENTRIES; $index++) {
            $probe['entries'][] = $this->entry('framework/cache/data/ab/cd/file'.$index, false);
        }
        $this->assertGreaterThan(UatStorageAcl::MAX_ENTRIES, count($probe['entries']));
        $this->assertContains('storage_acl_unverifiable', UatStorageAcl::evaluate($probe, self::STORAGE)['refusals'], 'more entries than the cap');

        $probe['entries'] = array_slice($probe['entries'], 0, UatStorageAcl::MAX_ENTRIES);
        $this->assertSame([], UatStorageAcl::evaluate($probe, self::STORAGE)['refusals'], 'exactly the cap');
        $probe['truncated'] = true;
        $this->assertContains('storage_acl_unverifiable', UatStorageAcl::evaluate($probe, self::STORAGE)['refusals'], 'probe stopped at the cap');
    }

    public function test_confirmed_runtime_file_disappearance_is_tolerated(): void
    {
        $this->assertSame([], $this->refusalsAfter(fn ($p) => array_replace($p, ['vanished' => 3])));
    }

    public function test_a_single_rule_serialised_as_an_object_is_still_evaluated(): void
    {
        $refusals = $this->refusalsAfter(fn ($p) => $this->changeEntry($p, 'logs/laravel.log', fn (array $e) => array_replace($e, [
            'rules' => ['sid' => self::EVERYONE, 'type' => 'Allow', 'inherited' => true, 'rights' => 1179817],
        ])));
        $this->assertContains('storage_not_restricted', $refusals);
    }

    public function test_the_baseline_tracks_fixed_directories_but_not_runtime_files_or_folders(): void
    {
        $baseline = UatStorageAcl::baseline($this->probe());
        $this->assertNotNull($baseline);

        $runtime = $this->probe();
        $runtime['entries'][] = $this->entry('framework/sessions/sessionfile0002', false);
        $runtime['entries'][] = $this->entry('framework/cache/data/ef', true);
        $runtime['entries'][] = $this->entry('framework/cache/data/ef/01', true);
        $runtime['entries'] = array_values(array_filter($runtime['entries'], fn ($e) => $e['path'] !== 'framework/cache/data/ab/cd'));
        $this->assertSame($baseline, UatStorageAcl::baseline($runtime), 'runtime files and folders appearing or disappearing');

        foreach (['', 'framework/sessions'] as $path) {
            $changed = $this->changeEntry($this->probe(), $path, fn (array $e) => array_replace($e, ['sddl' => $e['sddl'].'(A;;FR;;;BU)']));
            $this->assertNotSame($baseline, UatStorageAcl::baseline($changed), $path);
        }
        $this->assertNull(UatStorageAcl::baseline(['entries' => []]));
    }

    public function test_refusal_codes_never_carry_paths_sids_or_sddl(): void
    {
        $probe = $this->changeEntry($this->probe(), '', function (array $e): array {
            $e['rules'][] = ['sid' => self::UNKNOWN, 'type' => 'Allow', 'inherited' => false, 'rights' => 1];

            return $e;
        });
        $probe['storage']['final'] = '\\\\?\\E:\\secret-location';
        $codes = implode(' ', UatStorageAcl::evaluate($probe, self::STORAGE)['refusals']);

        $this->assertNotSame('', $codes);
        $this->assertMatchesRegularExpression('/^[a-z_ ]+$/', $codes);
    }

    public function test_probe_exceptions_and_unusable_output_fail_closed(): void
    {
        $throwing = new class extends UatStorageAcl
        {
            public function inspect(string $storage, string $base): ?array
            {
                throw new RuntimeException('probe exploded with D:\\secret');
            }
        };
        $this->assertSame(['refusals' => ['storage_identity_unverifiable'], 'baseline' => null], $throwing->check(self::STORAGE, 'D:\\repo'));

        foreach ([['not json', true], ['{"ok":true', true], ['{"ok":false}', true], ['', false]] as [$output, $successful]) {
            $acl = new class($output, $successful) extends UatStorageAcl
            {
                public function __construct(private string $output, private bool $successful) {}

                protected function createProcess(array $command, array $environment): Process
                {
                    return new FakeProbeProcess($this->output, $this->successful);
                }
            };
            $this->assertSame(['storage_identity_unverifiable'], $acl->check(self::STORAGE, 'D:\\repo')['refusals'], $output);
        }
    }

    public function test_the_probe_uses_a_short_command_with_the_script_on_stdin_and_paths_in_the_environment(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('The storage probe runs only on Windows.');
        }
        $acl = new class extends UatStorageAcl
        {
            /** @var list<array{command: array, environment: array, process: FakeProbeProcess}> */
            public array $created = [];

            protected function createProcess(array $command, array $environment): Process
            {
                $process = new FakeProbeProcess('{"ok":false}', true);
                $this->created[] = ['command' => $command, 'environment' => $environment, 'process' => $process];

                return $process;
            }
        };
        $acl->check(self::STORAGE, 'D:\\repo');

        $this->assertCount(1, $acl->created);
        $created = $acl->created[0];
        $this->assertSame(UatStorageAcl::probeCommand(), $created['command']);
        $this->assertSame(['HRMS_UAT_ACL_STORAGE' => self::STORAGE, 'HRMS_UAT_ACL_BASE' => 'D:\\repo'], $created['environment']);
        $this->assertSame(UatStorageAcl::probeScript(), $created['process']->getInput(), 'the script arrives on stdin');
        $commandLine = implode(' ', $created['command']);
        $this->assertStringNotContainsString('uat-runtime', $commandLine);
        $this->assertStringNotContainsString('repo', $commandLine);
        $this->assertStringNotContainsString('-EncodedCommand', $commandLine);
        $this->assertStringNotContainsString('Add-Type', $commandLine);
    }

    public function test_the_probe_command_line_stays_far_below_the_cmd_exe_limit(): void
    {
        $command = UatStorageAcl::probeCommand();
        $this->assertSame('-Command', $command[3]);
        $this->assertSame(UatStorageAcl::POWERSHELL_COMMAND, $command[4]);
        // Symfony wraps the quoted arguments as: <ComSpec> /V:ON /E:ON /D /C ( ... ); allow 300 characters for that.
        $this->assertLessThan(UatStorageAcl::CMD_LINE_LIMIT, strlen(implode(' ', $command)) + 300);
        $this->assertLessThan(200, strlen(UatStorageAcl::POWERSHELL_COMMAND));
        $this->assertGreaterThan(UatStorageAcl::CMD_LINE_LIMIT, strlen(base64_encode((string) mb_convert_encoding(UatStorageAcl::probeScript(), 'UTF-16LE', 'UTF-8'))), 'the script itself could never have been passed on the command line');
        foreach (['%', '!', '^', '&', '|', '<', '>', '"'] as $character) {
            $this->assertStringNotContainsString($character, UatStorageAcl::POWERSHELL_COMMAND, 'cmd.exe metacharacter '.$character);
        }
    }

    public function test_the_probe_script_is_read_only_ascii_and_handles_deletion_and_reparse_points_safely(): void
    {
        $script = UatStorageAcl::probeScript();

        $this->assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]*$/', $script, 'ASCII only, so the stdin code page cannot alter it');
        foreach (['Set-Acl', 'icacls', 'New-Item', 'Remove-Item', 'Set-Item', 'Out-File', 'SetAccessRule', 'takeown', 'Invoke-Expression', 'SetSecurityInfo', 'exit ', '-Recurse', 'Get-ChildItem'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $script, $forbidden);
        }
        // Native implementation is in the separately verified precompiled helper.
        // Native source and behavior require separate verification.
        $this->assertStringContainsString('RawSecurityDescriptor', $script);
        $this->assertStringContainsString("'null'", $script);
        $this->assertStringContainsString("'empty'", $script);
        $this->assertStringNotContainsStringIgnoringCase('Add-Type', $script);
        $this->assertStringContainsString('C:\\ProgramData\\NREE-HRMS\\UAT\\Native\\HrmsUatPathProbe.dll', $script);
        $this->assertStringContainsString('$helperBytes.Length -ne 5632', $script);

        // Read, hash, reject mismatches, then load the same verified bytes.
        $sequence = [
            '$helperBytes = [IO.File]::ReadAllBytes($helperFile)',
            '$sha.ComputeHash($helperBytes)',
            "if (\$helperHash -cne '5A5FBB092353750237F696DF9A60708920FE032541589410C5DB6359242F5A1A')",
            "throw 'helper_integrity'",
            '$assembly = [Reflection.Assembly]::Load($helperBytes)',
        ];

        $previous = -1;
        foreach ($sequence as $expression) {
            $position = strpos($script, $expression);
            $this->assertNotFalse($position, $expression);
            $this->assertGreaterThan($previous, $position, $expression);
            $previous = $position;
        }

        $this->assertStringContainsString('[HrmsUatPathProbe]::Snapshot($full)', $script);
        $this->assertStringContainsString('[HrmsUatPathProbe]::Missing($item[1])', $script);
        $this->assertStringContainsString('[HrmsUatPathProbe]::Snapshot($item[1])', $script);
        $this->assertStringContainsString("if (\$snap[0] -eq 'missing' -and -not \$isRequired)", $script);
        $this->assertStringContainsString("throw 'replaced'", $script);
        $this->assertStringContainsString('-not $child.reparse', $script, 'never descends into a reparse point');
        $this->assertStringContainsString('-ge '.UatStorageAcl::MAX_ENTRIES, $script);
        $this->assertStringContainsString('{"ok":false}', $script);
        $this->assertStringNotContainsString('$_.Exception', $script);
        foreach (UatStorageAcl::REQUIRED_DIRECTORIES as $directory) {
            $this->assertStringContainsString("'".$directory."'", $script);
        }
    }
}

/**
 * A process double that never starts anything.
 */
final class FakeProbeProcess extends Process
{
    public function __construct(private string $fakeOutput, private bool $fakeSuccessful)
    {
        parent::__construct(['pay-m1c-t1d-2s-fake-probe']);
    }

    public function start(?callable $callback = null, array $env = []): void {}

    public function wait(?callable $callback = null): int
    {
        return $this->fakeSuccessful ? 0 : 1;
    }

    public function isSuccessful(): bool
    {
        return $this->fakeSuccessful;
    }

    public function getOutput(): string
    {
        return $this->fakeOutput;
    }
}
