<?php

namespace App\Uat;

use Dotenv\Dotenv;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * PAY-M1c-T1D-1S: fail-closed guard for the dedicated UAT runtime.
 *
 * It is enabled only by the process flag HRMS_UAT_DATABASE_ONLY=1 and then
 * accepts a request only when BOTH the effective configuration and the live
 * PostgreSQL identity match the fixed UAT target. Any mismatch, missing value,
 * conflicting flag or probe failure is a refusal. Refusal codes never contain
 * configuration values, credentials, SQL or exception details, and the HTTP
 * refusal body is one fixed sentence.
 *
 * The existing test-database guard (RequireLocalTestDatabase,
 * LocalTestDatabaseGuard) is separate and unchanged.
 */
class UatRuntimeGuard
{
    public const FLAG = 'HRMS_UAT_DATABASE_ONLY';

    /** Flags of other guarded modes; any of them set alongside the UAT flag is a conflict. */
    public const CONFLICTING_FLAGS = ['HRMS_TEST_DATABASE_ONLY', 'HRMS_UAT_DEMO_LOGIN', 'HRMS_DEVICE_LOG_FIXTURE'];

    public const DATABASE = 'proedge_new_hrms_uat';

    public const HOST = '127.0.0.1';

    public const PORT = 5432;

    public const SYSTEM_IDENTIFIER = '7694707497988598612';

    public const RUNTIME_ROLE = 'hrms_uat_app';

    public const APP_ENV = 'uat';

    public const FRONTEND_PORT = 8784;

    public const BACKEND_PORT = 8785;

    public const APP_URL = 'http://127.0.0.1:8784';

    public const SESSION_COOKIE = 'hrms_uat_session';

    public const LOG_LEVELS = ['warning', 'error', 'critical', 'alert', 'emergency'];

    public const REFUSAL_MESSAGE = 'This UAT server refused the request.';

    /**
     * PAY-M1c-T1D-2S (L1): the only DB_* process variables the UAT runtime
     * accepts. Any other DB_* variable is an unexpected connection override.
     */
    public const ALLOWED_DATABASE_ENVIRONMENT = [
        'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'DB_URL', 'DB_MASK_BINDINGS', 'DB_SSLMODE', 'DB_CHARSET',
    ];

    /** PAY-M1c-T1D-2S (L1): keys of config/database.php pgsql; anything else is an override. */
    public const ALLOWED_CONNECTION_KEYS = [
        'driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset', 'prefix',
        'prefix_indexes', 'search_path', 'sslmode', 'timezone', 'mask_bindings_in_exception_messages',
    ];

    /** PAY-M1c-T1D-2S (L1): DB_SSLMODE may be unset (default prefer) or one of these (T1D-2D). */
    public const ALLOWED_SSL_MODES = ['prefer', 'disable'];

    public function __construct(private UatIdentityProbe $probe) {}

    /**
     * 'off' when the flag is absent or empty, 'on' only for exactly "1",
     * otherwise 'invalid' (which is refused rather than read as off).
     */
    public static function flagState(): string
    {
        $value = self::processValue(self::FLAG);
        if ($value === null || $value === '') {
            return 'off';
        }

        return $value === '1' ? 'on' : 'invalid';
    }

    /**
     * True when the default connection is configured for the UAT database.
     * Used to fail closed when the UAT database is reached without the guard.
     */
    public static function configuredForUatDatabase(): bool
    {
        $default = config('database.default');
        $database = is_string($default) ? config('database.connections.'.$default.'.database') : null;

        return $database === self::DATABASE;
    }

    /**
     * Complete check used by every guarded request: configuration, PHP runtime
     * settings of this process, and the live database identity.
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        return $this->evaluate(true);
    }

    /**
     * Check used by the launcher, whose own PHP settings are not the serving
     * process settings (those are checked separately and again per request).
     *
     * @return list<string>
     */
    public function launchRefusals(): array
    {
        return $this->evaluate(false);
    }

    public static function refusalResponse(): JsonResponse
    {
        return new JsonResponse(['message' => self::REFUSAL_MESSAGE], 503, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    public static function configurationRefusals(array $facts): array
    {
        $refusals = [];
        $add = function (bool $failed, string $code) use (&$refusals): void {
            if ($failed && ! in_array($code, $refusals, true)) {
                $refusals[] = $code;
            }
        };

        $add(($facts['flag'] ?? null) !== '1', 'guard_not_enabled');
        foreach ((array) ($facts['conflicting_flags'] ?? ['unknown' => 'unknown']) as $value) {
            $add($value !== null && $value !== '' && $value !== false, 'conflicting_flags');
        }
        $add(($facts['configuration_cached'] ?? true) !== false, 'configuration_cached');
        $add(($facts['app_env'] ?? null) !== self::APP_ENV, 'wrong_app_env');
        $add(($facts['app_debug'] ?? true) !== false, 'debug_enabled');
        $add(($facts['app_url'] ?? null) !== self::APP_URL, 'wrong_app_url');
        $appKey = $facts['app_key'] ?? null;
        $add(! is_string($appKey) || $appKey === '', 'app_key_not_isolated');
        $add(($facts['environment_file_readable'] ?? false) !== true, 'environment_file_unverifiable');
        $fileKey = $facts['environment_file_app_key'] ?? null;
        $add(is_string($appKey) && is_string($fileKey) && $fileKey !== '' && hash_equals($fileKey, $appKey), 'app_key_not_isolated');

        $add(($facts['default_connection'] ?? null) !== 'pgsql' || ($facts['driver'] ?? null) !== 'pgsql', 'wrong_connection');
        $url = $facts['database_url'] ?? null;
        $add($url !== null && $url !== '', 'database_url_set');
        $add(($facts['host'] ?? null) !== self::HOST, 'wrong_database_configuration');
        $add((string) ($facts['port'] ?? '') !== (string) self::PORT, 'wrong_database_configuration');
        $add(($facts['database'] ?? null) !== self::DATABASE, 'wrong_database_configuration');
        $add(($facts['username'] ?? null) !== self::RUNTIME_ROLE, 'unexpected_role');
        $password = $facts['password'] ?? null;
        $add(! is_string($password) || $password === '', 'database_credentials_not_isolated');
        $filePassword = $facts['environment_file_db_password'] ?? null;
        $add(is_string($password) && is_string($filePassword) && $filePassword !== '' && hash_equals($filePassword, $password), 'database_credentials_not_isolated');
        $fileUser = $facts['environment_file_db_username'] ?? null;
        $add(is_string($fileUser) && $fileUser !== '' && $fileUser === ($facts['username'] ?? null), 'database_credentials_not_isolated');
        $add(($facts['mask_bindings'] ?? false) !== true, 'binding_masking_disabled');

        // PAY-M1c-T1D-2S (L1): libpq variables, DATABASE_URL and unexpected DB_* or connection keys.
        $libpq = $facts['libpq_overrides'] ?? null;
        $add(! is_array($libpq) || $libpq !== [], 'libpq_override');
        $add(($facts['database_url_environment'] ?? true) !== false, 'database_url_set');
        $environment = $facts['database_environment'] ?? null;
        $add(! is_array($environment) || self::databaseEnvironmentRefused($environment), 'unexpected_database_override');
        $keys = $facts['connection_keys'] ?? null;
        $add(! is_array($keys) || array_diff($keys, self::ALLOWED_CONNECTION_KEYS) !== [], 'unexpected_database_override');
        $add(! in_array($facts['sslmode'] ?? null, self::ALLOWED_SSL_MODES, true), 'unexpected_database_override');
        $add(($facts['charset'] ?? null) !== 'utf8', 'unexpected_database_override');
        $add(($facts['search_path'] ?? null) !== 'public' || ($facts['prefix'] ?? null) !== '', 'unexpected_database_override');

        $add(($facts['session_driver'] ?? null) !== 'file', 'session_not_isolated');
        $add(($facts['session_cookie'] ?? null) !== self::SESSION_COOKIE, 'session_not_isolated');
        $add(($facts['session_encrypt'] ?? false) !== true, 'session_not_isolated');
        $add(($facts['session_http_only'] ?? false) !== true, 'session_not_isolated');
        $add(($facts['session_same_site'] ?? null) !== 'strict', 'session_not_isolated');

        $storage = $facts['storage_path'] ?? null;
        $base = $facts['base_path'] ?? null;
        $sessionFiles = $facts['session_files'] ?? null;
        $logPath = $facts['log_path'] ?? null;
        // PAY-M1c-T1D-2S-F2: a NUL byte in any path operand is refused before any realpath()
        // or other filesystem resolution; the dependent isolation checks then fail closed.
        $nulPath = false;
        foreach ([$storage, $base, $sessionFiles, $logPath, $facts['storage_env'] ?? null] as $path) {
            $nulPath = $nulPath || (is_string($path) && self::containsNul($path));
        }
        $add($nulPath, 'storage_identity_unverifiable');
        $add($nulPath, 'storage_not_isolated');
        $add($nulPath, 'session_not_isolated');
        $add($nulPath, 'logging_not_restricted');
        if (! $nulPath) {
            $add(! is_string($storage) || $storage === '' || ! is_string($base) || $base === '' || self::within($storage, $base), 'storage_not_isolated');
            $add(($facts['storage_env'] ?? null) === null || ! is_string($storage) || ! self::samePath((string) $facts['storage_env'], $storage), 'storage_not_isolated');
            $add(! is_string($sessionFiles) || ! is_string($storage) || ! self::within($sessionFiles, $storage), 'session_not_isolated');
        }

        // PAY-M1c-T1D-2S (L2): cheap per-request path form checks. The launcher
        // additionally verifies Windows file identity, drive type and ACLs.
        foreach (['storage_path', 'storage_env', 'base_path', 'session_files', 'log_path'] as $field) {
            $value = $facts[$field] ?? null;
            $add(is_string($value) && self::unsafePathForm($value), 'storage_identity_unverifiable');
        }
        $add(($facts['storage_exists'] ?? false) !== true, 'storage_identity_unverifiable');
        $add(($facts['storage_canonical'] ?? false) !== true, 'storage_identity_unverifiable');

        $add(! in_array($facts['log_driver'] ?? null, ['single', 'daily'], true), 'logging_not_restricted');
        $add(! in_array($facts['log_level'] ?? null, self::LOG_LEVELS, true), 'logging_not_restricted');
        $add($nulPath || ! is_string($logPath) || ! is_string($storage) || ! self::within($logPath, $storage), 'logging_not_restricted');

        return $refusals;
    }

    /**
     * @param  array<string, mixed>  $ini
     * @return list<string>
     */
    public static function runtimeSettingRefusals(array $ini): array
    {
        $on = fn (mixed $v): bool => in_array(strtolower((string) $v), ['1', 'on', 'true', 'yes'], true);
        $off = fn (mixed $v): bool => $v !== false && $v !== null && in_array(strtolower((string) $v), ['0', '', 'off', 'false', 'no'], true);

        $failed = ! array_key_exists('zend.exception_ignore_args', $ini) || ! $on($ini['zend.exception_ignore_args'])
            || ! array_key_exists('display_errors', $ini) || ! $off($ini['display_errors'])
            || ! array_key_exists('expose_php', $ini) || ! $off($ini['expose_php']);

        return $failed ? ['php_runtime_settings'] : [];
    }

    /**
     * @param  array<string, mixed>|null  $identity
     * @return list<string>
     */
    public static function identityRefusals(?array $identity): array
    {
        if ($identity === null) {
            return ['identity_unavailable'];
        }
        $refusals = [];
        $add = function (bool $failed, string $code) use (&$refusals): void {
            if ($failed && ! in_array($code, $refusals, true)) {
                $refusals[] = $code;
            }
        };

        $add(($identity['database_name'] ?? null) !== self::DATABASE, 'wrong_database');
        $add(($identity['server_address'] ?? null) !== self::HOST, 'wrong_host');
        $add((string) ($identity['server_port'] ?? '') !== (string) self::PORT, 'wrong_port');
        $system = $identity['system_identifier'] ?? null;
        $add($system === null || $system === '', 'system_identifier_unverifiable');
        $add($system !== null && $system !== '' && (string) $system !== self::SYSTEM_IDENTIFIER, 'wrong_server');
        $add(($identity['current_role_name'] ?? null) !== self::RUNTIME_ROLE, 'unexpected_role');
        $add(($identity['session_role_name'] ?? null) !== self::RUNTIME_ROLE, 'unexpected_role');
        $add(($identity['is_superuser'] ?? null) !== false, 'superuser_runtime');
        $add(($identity['has_privileged_attributes'] ?? null) !== false, 'privileged_role');
        $add(($identity['owns_database'] ?? null) !== false, 'database_owner_runtime');
        $add(($identity['owns_objects'] ?? null) !== false, 'object_owner_runtime');

        return $refusals;
    }

    /**
     * Effective configuration of this process. Never logged or returned to a
     * client; only the refusal codes derived from it leave the guard.
     *
     * @return array<string, mixed>
     */
    public static function facts(): array
    {
        $default = config('database.default');
        $connection = is_string($default) ? (array) config('database.connections.'.$default, []) : [];
        $logChannel = config('logging.default');
        $log = is_string($logChannel) ? (array) config('logging.channels.'.$logChannel, []) : [];
        $file = self::environmentFile();
        $conflicting = [];
        foreach (self::CONFLICTING_FLAGS as $flag) {
            $conflicting[$flag] = self::processValue($flag);
        }
        $names = self::environmentNames();
        $storage = app()->storagePath();

        return [
            'flag' => self::processValue(self::FLAG),
            'conflicting_flags' => $conflicting,
            'configuration_cached' => app()->configurationIsCached(),
            'app_env' => app()->environment(),
            'app_debug' => config('app.debug'),
            'app_url' => config('app.url'),
            'app_key' => config('app.key'),
            'environment_file_readable' => $file['readable'],
            'environment_file_app_key' => $file['values']['APP_KEY'] ?? null,
            'environment_file_db_username' => $file['values']['DB_USERNAME'] ?? null,
            'environment_file_db_password' => $file['values']['DB_PASSWORD'] ?? null,
            'default_connection' => $default,
            'driver' => $connection['driver'] ?? null,
            'database_url' => $connection['url'] ?? null,
            'host' => $connection['host'] ?? null,
            'port' => $connection['port'] ?? null,
            'database' => $connection['database'] ?? null,
            'username' => $connection['username'] ?? null,
            'password' => $connection['password'] ?? null,
            'mask_bindings' => $connection['mask_bindings_in_exception_messages'] ?? null,
            'libpq_overrides' => self::libpqOverrideNames($names),
            'database_url_environment' => self::databaseUrlNames($names) !== [],
            'database_environment' => self::databaseEnvironment($names),
            'connection_keys' => array_keys($connection),
            'charset' => $connection['charset'] ?? null,
            'sslmode' => $connection['sslmode'] ?? null,
            'search_path' => $connection['search_path'] ?? null,
            'prefix' => $connection['prefix'] ?? null,
            'storage_exists' => is_dir($storage),
            'storage_canonical' => self::isCanonical($storage),
            'session_driver' => config('session.driver'),
            'session_cookie' => config('session.cookie'),
            'session_encrypt' => config('session.encrypt'),
            'session_http_only' => config('session.http_only'),
            'session_same_site' => config('session.same_site'),
            'session_files' => config('session.files'),
            'storage_path' => $storage,
            'storage_env' => self::processValue('LARAVEL_STORAGE_PATH'),
            'base_path' => app()->basePath(),
            'log_driver' => $log['driver'] ?? null,
            'log_level' => $log['level'] ?? null,
            'log_path' => $log['path'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function iniSettings(): array
    {
        return [
            'zend.exception_ignore_args' => ini_get('zend.exception_ignore_args'),
            'display_errors' => ini_get('display_errors'),
            'expose_php' => ini_get('expose_php'),
        ];
    }

    /**
     * @return list<string>
     */
    private function evaluate(bool $includeRuntimeSettings): array
    {
        try {
            $refusals = self::configurationRefusals(self::facts());
            if ($includeRuntimeSettings) {
                $refusals = array_merge($refusals, self::runtimeSettingRefusals(self::iniSettings()));
            }
            // The live identity is read only when configuration already points at the UAT target.
            if ($refusals !== []) {
                return array_values(array_unique($refusals));
            }

            return array_values(array_unique(self::identityRefusals($this->probe->read())));
        } catch (Throwable) {
            return ['guard_failure'];
        }
    }

    /**
     * Values from the .env file, parsed (not loaded) only to prove that the UAT
     * key and credentials are not the development fallbacks. Never exposed.
     *
     * @return array{readable: bool, values: array<string, string|null>}
     */
    private static function environmentFile(): array
    {
        $path = app()->environmentFilePath();
        if (! file_exists($path)) {
            return ['readable' => true, 'values' => []];
        }
        try {
            $contents = is_readable($path) ? file_get_contents($path) : false;
            if ($contents === false) {
                return ['readable' => false, 'values' => []];
            }

            return ['readable' => true, 'values' => Dotenv::parse($contents)];
        } catch (Throwable) {
            return ['readable' => false, 'values' => []];
        }
    }

    /**
     * PAY-M1c-T1D-2S (L1): names of every variable visible to this process
     * (OS environment, $_ENV and $_SERVER). Values are not collected here.
     *
     * @return list<string>
     */
    public static function environmentNames(): array
    {
        $environment = getenv();
        $names = array_merge(
            is_array($environment) ? array_keys($environment) : [],
            array_keys($_ENV),
            array_keys($_SERVER),
        );

        return array_values(array_unique(array_map('strval', $names)));
    }

    /**
     * libpq reads every PG* variable (PGOPTIONS, PGSERVICE, PGPASSFILE,
     * PGSSLMODE, ...). Windows variable names are case-insensitive, so the
     * match is too.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function libpqOverrideNames(array $names): array
    {
        return array_values(array_filter($names, fn (string $name): bool => preg_match('/^PG/i', $name) === 1));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function databaseUrlNames(array $names): array
    {
        return array_values(array_filter($names, fn (string $name): bool => strcasecmp($name, 'DATABASE_URL') === 0));
    }

    /**
     * Upper-cased DB_* variable names with their values. Never logged or returned.
     *
     * @param  list<string>  $names
     * @return array<string, string|null>
     */
    private static function databaseEnvironment(array $names): array
    {
        $environment = [];
        foreach ($names as $name) {
            if (stripos($name, 'DB_') === 0) {
                $environment[strtoupper($name)] = self::processValue($name);
            }
        }

        return $environment;
    }

    /**
     * @param  array<array-key, mixed>  $environment
     */
    public static function databaseEnvironmentRefused(array $environment): bool
    {
        foreach ($environment as $key => $value) {
            $key = strtoupper((string) $key);
            $value = is_scalar($value) ? (string) $value : null;
            if (! in_array($key, self::ALLOWED_DATABASE_ENVIRONMENT, true)
                || ($key === 'DB_CONNECTION' && $value !== 'pgsql')
                || ($key === 'DB_URL' && $value !== null && $value !== '')
                || ($key === 'DB_SSLMODE' && ! in_array($value, self::ALLOWED_SSL_MODES, true))
                || ($key === 'DB_CHARSET' && $value !== 'utf8')) {
                return true;
            }
        }

        return false;
    }

    /**
     * PAY-M1c-T1D-2S (L2): UNC (\\server\share), device and extended-length
     * (\\.\, \\?\, \??\) path forms are never accepted for UAT paths.
     */
    public static function unsafePathForm(string $path): bool
    {
        return str_contains($path, "\0") || preg_match('#^([\\\\/]{2}|\\\\\?\?\\\\)#', $path) === 1;
    }

    /**
     * The path exists and already is its own canonical form (realpath expands
     * 8.3 short names, ".." and trailing dots); case and slashes are ignored.
     */
    public static function isCanonical(string $path): bool
    {
        // PAY-M1c-T1D-2S-F2: never pass a NUL-byte path to realpath() (it throws ValueError).
        if (self::containsNul($path)) {
            return false;
        }
        $real = realpath($path);
        $plain = fn (string $value): string => rtrim(strtolower(str_replace('\\', '/', $value)), '/');

        return $real !== false && $plain($real) === $plain($path);
    }

    private static function processValue(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    public static function containsNul(string $path): bool
    {
        return str_contains($path, "\0");
    }

    private static function normalise(string $path): string
    {
        $real = realpath($path);
        $path = $real === false ? $path : $real;

        return rtrim(strtolower(str_replace('\\', '/', $path)), '/');
    }

    private static function samePath(string $a, string $b): bool
    {
        return self::normalise($a) === self::normalise($b);
    }

    private static function within(string $path, string $root): bool
    {
        $path = self::normalise($path);
        $root = self::normalise($root);

        return $path === $root || str_starts_with($path.'/', $root.'/');
    }
}
