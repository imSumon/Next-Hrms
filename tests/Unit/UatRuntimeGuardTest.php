<?php

namespace Tests\Unit;

use App\Console\LocalTestDatabaseGuard;
use App\Uat\UatRuntimeGuard;
use PHPUnit\Framework\TestCase;

/**
 * PAY-M1c-T1D-1S: pure checks of the UAT guard decisions. No application,
 * database or network is used; every fact is supplied by the test.
 */
class UatRuntimeGuardTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function validFacts(): array
    {
        return [
            'flag' => '1',
            'conflicting_flags' => ['HRMS_TEST_DATABASE_ONLY' => null, 'HRMS_UAT_DEMO_LOGIN' => null, 'HRMS_DEVICE_LOG_FIXTURE' => null],
            'configuration_cached' => false,
            'app_env' => 'uat',
            'app_debug' => false,
            'app_url' => 'http://127.0.0.1:8784',
            'app_key' => 'base64:uat-only-key',
            'environment_file_readable' => true,
            'environment_file_app_key' => 'base64:development-key',
            'environment_file_db_username' => 'postgres',
            'environment_file_db_password' => 'development-password',
            'default_connection' => 'pgsql',
            'driver' => 'pgsql',
            'database_url' => null,
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => 'proedge_new_hrms_uat',
            'username' => 'hrms_uat_app',
            'password' => 'uat-runtime-password',
            'mask_bindings' => true,
            'libpq_overrides' => [],
            'database_url_environment' => false,
            'database_environment' => ['DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '5432', 'DB_DATABASE' => 'proedge_new_hrms_uat', 'DB_USERNAME' => 'hrms_uat_app', 'DB_PASSWORD' => 'uat-runtime-password', 'DB_URL' => '', 'DB_MASK_BINDINGS' => 'true'],
            'connection_keys' => ['driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset', 'prefix', 'prefix_indexes', 'search_path', 'sslmode', 'timezone', 'mask_bindings_in_exception_messages'],
            'charset' => 'utf8',
            'sslmode' => 'prefer',
            'search_path' => 'public',
            'prefix' => '',
            'storage_exists' => true,
            'storage_canonical' => true,
            'session_driver' => 'file',
            'session_cookie' => 'hrms_uat_session',
            'session_encrypt' => true,
            'session_http_only' => true,
            'session_same_site' => 'strict',
            'session_files' => '/srv/uat-runtime/storage/framework/sessions',
            'storage_path' => '/srv/uat-runtime/storage',
            'storage_env' => '/srv/uat-runtime/storage',
            'base_path' => '/srv/next-hrms',
            'log_driver' => 'single',
            'log_level' => 'warning',
            'log_path' => '/srv/uat-runtime/storage/logs/laravel.log',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validIdentity(): array
    {
        return [
            'database_name' => 'proedge_new_hrms_uat',
            'server_address' => '127.0.0.1',
            'server_port' => 5432,
            'system_identifier' => '7694707497988598612',
            'current_role_name' => 'hrms_uat_app',
            'session_role_name' => 'hrms_uat_app',
            'is_superuser' => false,
            'has_privileged_attributes' => false,
            'owns_database' => false,
            'owns_objects' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validIni(): array
    {
        return ['zend.exception_ignore_args' => '1', 'display_errors' => '0', 'expose_php' => ''];
    }

    public function test_a_valid_uat_configuration_identity_and_runtime_are_accepted(): void
    {
        $this->assertSame([], UatRuntimeGuard::configurationRefusals($this->validFacts()));
        $this->assertSame([], UatRuntimeGuard::identityRefusals($this->validIdentity()));
        $this->assertSame([], UatRuntimeGuard::runtimeSettingRefusals($this->validIni()));
    }

    public function test_a_wrong_live_database_host_port_or_server_is_refused(): void
    {
        $cases = [
            ['database_name', 'proedge_new_hrms_test', 'wrong_database'],
            ['database_name', 'proedge_new_hrms', 'wrong_database'],
            ['database_name', 'proedge_new_hrms_uat_restorecheck', 'wrong_database'],
            ['server_address', '192.168.0.10', 'wrong_host'],
            ['server_port', 5433, 'wrong_port'],
            ['system_identifier', '1111111111111111111', 'wrong_server'],
        ];
        foreach ($cases as [$field, $value, $code]) {
            $identity = array_replace($this->validIdentity(), [$field => $value]);
            $this->assertContains($code, UatRuntimeGuard::identityRefusals($identity), $field);
        }
    }

    public function test_an_unexpected_runtime_role_is_refused(): void
    {
        foreach (['current_role_name', 'session_role_name'] as $field) {
            foreach (['postgres', 'hrms_uat_owner', null] as $role) {
                $identity = array_replace($this->validIdentity(), [$field => $role]);
                $this->assertContains('unexpected_role', UatRuntimeGuard::identityRefusals($identity));
            }
        }
        $this->assertContains('unexpected_role', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['username' => 'postgres'])));
    }

    public function test_superuser_owner_and_privileged_roles_are_refused(): void
    {
        $cases = [
            ['is_superuser', true, 'superuser_runtime'],
            ['owns_database', true, 'database_owner_runtime'],
            ['owns_objects', true, 'object_owner_runtime'],
            ['has_privileged_attributes', true, 'privileged_role'],
        ];
        foreach ($cases as [$field, $value, $code]) {
            $identity = array_replace($this->validIdentity(), [$field => $value]);
            $this->assertContains($code, UatRuntimeGuard::identityRefusals($identity), $field);
        }
    }

    public function test_missing_or_unverifiable_identity_is_refused(): void
    {
        $this->assertSame(['identity_unavailable'], UatRuntimeGuard::identityRefusals(null));
        $this->assertContains('system_identifier_unverifiable', UatRuntimeGuard::identityRefusals(array_replace($this->validIdentity(), ['system_identifier' => null])));
        foreach (array_keys($this->validIdentity()) as $field) {
            $identity = $this->validIdentity();
            unset($identity[$field]);
            $this->assertNotSame([], UatRuntimeGuard::identityRefusals($identity), $field);
        }
        // A truthy but non-boolean flag is not proof of a non-superuser.
        $this->assertContains('superuser_runtime', UatRuntimeGuard::identityRefusals(array_replace($this->validIdentity(), ['is_superuser' => 'f'])));
    }

    public function test_conflicting_or_missing_guard_flags_are_refused(): void
    {
        foreach (['HRMS_TEST_DATABASE_ONLY' => '1', 'HRMS_UAT_DEMO_LOGIN' => '1', 'HRMS_DEVICE_LOG_FIXTURE' => 'C:/fixture.sqlite'] as $flag => $value) {
            $facts = $this->validFacts();
            $facts['conflicting_flags'][$flag] = $value;
            $this->assertContains('conflicting_flags', UatRuntimeGuard::configurationRefusals($facts), $flag);
        }
        $facts = $this->validFacts();
        unset($facts['conflicting_flags']);
        $this->assertContains('conflicting_flags', UatRuntimeGuard::configurationRefusals($facts));
        foreach ([null, '', '0', 'true'] as $flag) {
            $this->assertContains('guard_not_enabled', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['flag' => $flag])));
        }
    }

    public function test_wrong_database_configuration_and_development_fallbacks_are_refused(): void
    {
        $cases = [
            ['database', 'proedge_new_hrms', 'wrong_database_configuration'],
            ['host', 'localhost', 'wrong_database_configuration'],
            ['port', '5433', 'wrong_database_configuration'],
            ['database_url', 'pgsql://elsewhere/db', 'database_url_set'],
            ['default_connection', 'sqlite', 'wrong_connection'],
            ['password', '', 'database_credentials_not_isolated'],
            ['password', 'development-password', 'database_credentials_not_isolated'],
            ['environment_file_db_username', 'hrms_uat_app', 'database_credentials_not_isolated'],
            ['app_key', 'base64:development-key', 'app_key_not_isolated'],
            ['app_key', '', 'app_key_not_isolated'],
            ['environment_file_readable', false, 'environment_file_unverifiable'],
            ['configuration_cached', true, 'configuration_cached'],
            ['app_env', 'local', 'wrong_app_env'],
            ['app_url', 'http://localhost:8000', 'wrong_app_url'],
        ];
        foreach ($cases as [$field, $value, $code]) {
            $this->assertContains($code, UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), [$field => $value])), $field);
        }
    }

    public function test_debug_and_binding_masking_are_required(): void
    {
        foreach ([true, null, 'false'] as $debug) {
            $this->assertContains('debug_enabled', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['app_debug' => $debug])));
        }
        foreach ([false, null, 'true', 1] as $mask) {
            $this->assertContains('binding_masking_disabled', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['mask_bindings' => $mask])));
        }
    }

    public function test_session_storage_and_logging_must_be_isolated(): void
    {
        $cases = [
            ['session_cookie', 'laravel-session', 'session_not_isolated'],
            ['session_driver', 'database', 'session_not_isolated'],
            ['session_encrypt', false, 'session_not_isolated'],
            ['session_same_site', 'lax', 'session_not_isolated'],
            ['session_files', '/srv/next-hrms/storage/framework/sessions', 'session_not_isolated'],
            ['storage_path', '/srv/next-hrms/storage', 'storage_not_isolated'],
            ['storage_env', null, 'storage_not_isolated'],
            ['log_level', 'debug', 'logging_not_restricted'],
            ['log_driver', 'stack', 'logging_not_restricted'],
            ['log_path', '/srv/next-hrms/storage/logs/laravel.log', 'logging_not_restricted'],
        ];
        foreach ($cases as [$field, $value, $code]) {
            $this->assertContains($code, UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), [$field => $value])), $field);
        }
    }

    public function test_php_runtime_settings_of_the_serving_process_are_required(): void
    {
        foreach ([
            ['zend.exception_ignore_args' => '0'],
            ['zend.exception_ignore_args' => ''],
            ['display_errors' => '1'],
            ['display_errors' => 'stderr'],
            ['expose_php' => '1'],
        ] as $override) {
            $this->assertSame(['php_runtime_settings'], UatRuntimeGuard::runtimeSettingRefusals(array_replace($this->validIni(), $override)));
        }
        $this->assertSame(['php_runtime_settings'], UatRuntimeGuard::runtimeSettingRefusals([]));
    }

    public function test_refusal_codes_never_carry_configuration_values(): void
    {
        $facts = array_replace($this->validFacts(), ['password' => 'development-password', 'app_key' => 'base64:development-key', 'database' => 'secret_db_name']);
        $codes = implode(' ', UatRuntimeGuard::configurationRefusals($facts));
        $this->assertStringNotContainsString('development-password', $codes);
        $this->assertStringNotContainsString('development-key', $codes);
        $this->assertStringNotContainsString('secret_db_name', $codes);
        $this->assertMatchesRegularExpression('/^[a-z_ ]+$/', $codes);
    }

    public function test_the_existing_test_database_guard_is_unchanged_and_distinct(): void
    {
        $this->assertSame('proedge_new_hrms_test', LocalTestDatabaseGuard::DATABASE);
        $this->assertTrue(LocalTestDatabaseGuard::accepts('proedge_new_hrms_test', '127.0.0.1'));
        $this->assertFalse(LocalTestDatabaseGuard::accepts('proedge_new_hrms_uat', '127.0.0.1'));
        $this->assertContains('wrong_database', UatRuntimeGuard::identityRefusals(array_replace($this->validIdentity(), ['database_name' => LocalTestDatabaseGuard::DATABASE])));
        $this->assertContains('HRMS_TEST_DATABASE_ONLY', UatRuntimeGuard::CONFLICTING_FLAGS);
    }

    // PAY-M1c-T1D-2S (L1, L2) ------------------------------------------------

    public function test_libpq_variables_are_refused_case_insensitively(): void
    {
        $names = ['PATH', 'PGOPTIONS', 'pgoptions', 'PGPASSFILE', 'PGSERVICE', 'PGSSLMODE', 'PgHost', 'PGDATABASE', 'APP_KEY', 'XPGOPTIONS'];
        $found = UatRuntimeGuard::libpqOverrideNames($names);
        $this->assertSame(['PGOPTIONS', 'pgoptions', 'PGPASSFILE', 'PGSERVICE', 'PGSSLMODE', 'PgHost', 'PGDATABASE'], $found);

        foreach ($found as $name) {
            $this->assertContains('libpq_override', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['libpq_overrides' => [$name]])), $name);
        }
        $facts = $this->validFacts();
        unset($facts['libpq_overrides']);
        $this->assertContains('libpq_override', UatRuntimeGuard::configurationRefusals($facts), 'a missing fact fails closed');
    }

    public function test_database_url_in_the_environment_is_refused(): void
    {
        $this->assertSame(['DATABASE_URL', 'database_url'], UatRuntimeGuard::databaseUrlNames(['DATABASE_URL', 'database_url', 'DB_URL', 'DATABASE_URLS']));
        $this->assertContains('database_url_set', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['database_url_environment' => true])));
        $facts = $this->validFacts();
        unset($facts['database_url_environment']);
        $this->assertContains('database_url_set', UatRuntimeGuard::configurationRefusals($facts));
    }

    public function test_database_environment_is_limited_to_the_allowlist(): void
    {
        $valid = $this->validFacts()['database_environment'];
        foreach ([
            ['DB_SOCKET' => '/tmp/socket'],
            ['DB_SEARCH_PATH' => 'other'],
            ['db_options' => 'x'],
            ['DB_CONNECTION' => 'mysql'],
            ['DB_URL' => 'pgsql://elsewhere/db'],
            ['DB_SSLMODE' => 'require'],
            ['DB_SSLMODE' => 'verify-full'],
            ['DB_SSLMODE' => ''],
            ['DB_CHARSET' => 'latin1'],
            ['DB_CHARSET' => ''],
        ] as $override) {
            $environment = array_replace($valid, $override);
            $label = (string) json_encode(array_keys($override));
            $this->assertTrue(UatRuntimeGuard::databaseEnvironmentRefused($environment), $label);
            $this->assertContains('unexpected_database_override', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['database_environment' => $environment])), $label);
        }
        foreach ([[], ['DB_SSLMODE' => 'prefer'], ['DB_SSLMODE' => 'disable'], ['DB_CHARSET' => 'utf8'], ['DB_URL' => '']] as $override) {
            $this->assertFalse(UatRuntimeGuard::databaseEnvironmentRefused(array_replace($valid, $override)), (string) json_encode($override));
        }
        $this->assertContains('unexpected_database_override', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['database_environment' => null])));
    }

    public function test_effective_connection_overrides_are_refused(): void
    {
        $keys = $this->validFacts()['connection_keys'];
        foreach ([
            ['connection_keys' => array_merge($keys, ['options'])],
            ['connection_keys' => array_merge($keys, ['sslrootcert'])],
            ['connection_keys' => null],
            ['sslmode' => 'require'],
            ['sslmode' => null],
            ['charset' => 'latin1'],
            ['search_path' => 'other,public'],
            ['prefix' => 'x_'],
        ] as $override) {
            $this->assertContains('unexpected_database_override', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), $override)), (string) json_encode(array_keys($override)));
        }
        $this->assertSame([], UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['sslmode' => 'disable'])));
    }

    public function test_unsafe_storage_path_forms_are_refused(): void
    {
        foreach (['\\\\server\\share\\storage', '//server/share/storage', '\\\\?\\D:\\uat\\storage', '\\\\.\\D:\\uat\\storage', '\\??\\D:\\uat', "D:/uat\0x"] as $path) {
            $this->assertTrue(UatRuntimeGuard::unsafePathForm($path), $path);
            $this->assertContains('storage_identity_unverifiable', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), ['storage_path' => $path, 'storage_env' => $path])), $path);
        }
        foreach (['D:\\uat-runtime\\storage', 'D:/uat-runtime/storage', '/srv/uat-runtime/storage'] as $path) {
            $this->assertFalse(UatRuntimeGuard::unsafePathForm($path), $path);
        }
        // PAY-M1c-T1D-2S-F2: a NUL byte in any single path operand is refused without reaching realpath().
        foreach (['storage_path', 'storage_env', 'base_path', 'session_files', 'log_path'] as $field) {
            $facts = $this->validFacts();
            $facts[$field] = $facts[$field]."\0suffix";
            $codes = UatRuntimeGuard::configurationRefusals($facts);
            foreach (['storage_identity_unverifiable', 'storage_not_isolated', 'session_not_isolated', 'logging_not_restricted'] as $code) {
                $this->assertContains($code, $codes, $field.' '.$code);
            }
            $this->assertMatchesRegularExpression('/^[a-z_ ]+$/', implode(' ', $codes), $field);
        }
        foreach (['storage_exists', 'storage_canonical'] as $field) {
            $this->assertContains('storage_identity_unverifiable', UatRuntimeGuard::configurationRefusals(array_replace($this->validFacts(), [$field => false])), $field);
            $facts = $this->validFacts();
            unset($facts[$field]);
            $this->assertContains('storage_identity_unverifiable', UatRuntimeGuard::configurationRefusals($facts), $field);
        }
    }

    public function test_canonical_paths_must_exist_and_resolve_to_themselves(): void
    {
        $directory = (string) realpath(sys_get_temp_dir());
        $this->assertTrue(UatRuntimeGuard::isCanonical($directory));
        $this->assertFalse(UatRuntimeGuard::isCanonical($directory.DIRECTORY_SEPARATOR.'pay-m1c-t1d-2s-missing-'.bin2hex(random_bytes(4))));
        $this->assertFalse(UatRuntimeGuard::isCanonical($directory.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.basename($directory)));
        // PAY-M1c-T1D-2S-F2: NUL-byte paths are not canonical and never reach realpath().
        $this->assertFalse(UatRuntimeGuard::isCanonical($directory."\0"));
        $this->assertFalse(UatRuntimeGuard::isCanonical("\0".$directory));
        $this->assertTrue(UatRuntimeGuard::containsNul("a\0b"));
        $this->assertFalse(UatRuntimeGuard::containsNul($directory));
    }

    public function test_l1_refusal_codes_never_carry_environment_values(): void
    {
        $facts = array_replace($this->validFacts(), [
            'libpq_overrides' => ['PGOPTIONS'],
            'database_environment' => ['DB_SSLMODE' => 'leaky-sslmode-value', 'DB_PASSWORD' => 'leaky-password'],
        ]);
        $codes = implode(' ', UatRuntimeGuard::configurationRefusals($facts));
        $this->assertStringNotContainsString('leaky', $codes);
        $this->assertStringNotContainsString('PGOPTIONS', $codes);
        $this->assertMatchesRegularExpression('/^[a-z_ ]+$/', $codes);
    }
}
