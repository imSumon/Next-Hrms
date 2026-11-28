<?php

namespace App\Audit;

/**
 * Context recorded with audit events written by console commands. The CLI has
 * no authenticated operator, so this never claims an identity: it states that
 * the operator is unauthenticated and records only environment facts that the
 * process itself reports (OS account and host), which are not verified.
 */
final class ConsoleProvenance
{
    /**
     * @return array{console: array{command: string, operator_identity: string, os_account: ?string, host: ?string}}
     */
    public static function context(string $command): array
    {
        $account = getenv('USERNAME') ?: getenv('USER') ?: null;
        $host = gethostname();

        return ['console' => [
            'command' => $command,
            'operator_identity' => 'unauthenticated_console',
            'os_account' => is_string($account) && $account !== '' ? $account : null,
            'host' => is_string($host) && $host !== '' ? $host : null,
        ]];
    }
}
