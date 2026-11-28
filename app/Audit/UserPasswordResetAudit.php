<?php

namespace App\Audit;

use App\Models\AuditEvent;
use App\Models\CompanyMembership;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * PAY-M1c-T1D-1S: builds the audit attributes for a guarded password reset,
 * one event per affected company membership. It records who acted (an
 * authorized operator user id, or null for the console, plus provenance),
 * the affected user, membership and company, and the reason. It never accepts
 * or records a password, password hash or remember token. It does not reset
 * anything itself.
 *
 * PAY-M1c-T1D-2S (L5): every recorded value is strictly typed and allowlisted.
 * Provenance must be exactly the ConsoleProvenance structure for an approved
 * command; the reason is an approved reason code plus a validated gate
 * reference, never free text; identifiers must be ULIDs as enforced by the
 * users, companies and company_memberships CHECK constraints. Key-name and
 * value pattern scans remain as supplementary protection only. The controlled
 * writer (L6) is deferred to PAY-M1c-T1D-3.
 */
final class UserPasswordResetAudit
{
    /** Key fragments refused anywhere in the provenance context (supplementary). */
    public const FORBIDDEN_KEY_FRAGMENTS = ['password', 'passwd', 'hash', 'token', 'secret', 'plaintext', 'credential'];

    /** Console commands allowed to record a password reset (the L6 command, T1D-3). */
    public const APPROVED_COMMANDS = ['hrms:uat-reset-user-password'];

    /** Approved reason codes; the recorded reason is "<code> (<gate reference>)". */
    public const REASON_CODES = ['uat_initial_credential_issue', 'uat_credential_rotation', 'uat_credential_compromise_response'];

    public const OPERATOR_IDENTITY = 'unauthenticated_console';

    /** Same pattern as the *_id_ulid_chk constraints. */
    public const ULID_PATTERN = '/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D';

    /** e.g. PAY-M1c-T1D-3 */
    public const GATE_REFERENCE_PATTERN = '/^PAY-M1c-[A-Z0-9]{1,12}(?:-[A-Z0-9]{1,12}){0,4}$/D';

    /** OS account and host name as reported by ConsoleProvenance. */
    public const PROVENANCE_VALUE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    /** Supplementary value patterns: password hashes, SCRAM verifiers, long token-like strings. */
    public const SECRET_VALUE_PATTERNS = [
        '/\$2[abxy]\$/',
        '/\$argon2/i',
        '/SCRAM-SHA-256\$/i',
        '/[A-Za-z0-9+\/_=-]{32,}/',
    ];

    /**
     * @param  array<string, mixed>  $provenance  ConsoleProvenance::context(<approved command>)
     * @return array<string, mixed> attributes for AuditEvent::query()->create()
     */
    public static function attributes(
        CompanyMembership $membership,
        ?string $actingUserId,
        string $reasonCode,
        string $gateReference,
        array $provenance,
        DateTimeInterface $actedAt,
    ): array {
        $membershipId = $membership->getKey();
        $userId = $membership->getAttribute('user_id');
        $companyId = $membership->getAttribute('company_id');
        foreach ([$membershipId, $userId, $companyId] as $value) {
            if (! self::isUlid($value)) {
                throw new InvalidArgumentException('A password reset audit needs an existing company membership.');
            }
        }
        if ($actingUserId !== null && ! self::isUlid($actingUserId)) {
            throw new InvalidArgumentException('The acting user id must be null or a user id.');
        }
        if (! in_array($reasonCode, self::REASON_CODES, true)) {
            throw new InvalidArgumentException('A password reset audit needs an approved reason code.');
        }
        if (preg_match(self::GATE_REFERENCE_PATTERN, $gateReference) !== 1) {
            throw new InvalidArgumentException('A password reset audit needs a valid gate reference.');
        }
        self::assertNoSensitiveKeys($provenance);
        $console = self::approvedProvenance($provenance);

        $attributes = [
            'company_id' => $companyId,
            'subject_kind' => AuditEvent::SUBJECT_COMPANY_MEMBERSHIP,
            'subject_id' => $membershipId,
            'action_kind' => AuditEvent::ACTION_USER_PASSWORD_RESET,
            'acting_user_id' => $actingUserId,
            'acted_at' => $actedAt,
            'previous_value' => null,
            'new_value' => [
                'user_id' => $userId,
                'company_id' => $companyId,
                'membership_id' => $membershipId,
                'console' => $console,
            ],
            'reason' => $reasonCode.' ('.$gateReference.')',
        ];
        self::assertNoSecretValues($attributes['new_value']);

        return $attributes;
    }

    /**
     * Exactly {console: {command, operator_identity, os_account, host}} with
     * an approved command; any other key, nesting or type is refused.
     *
     * @param  array<array-key, mixed>  $provenance
     * @return array{command: string, operator_identity: string, os_account: ?string, host: ?string}
     */
    public static function approvedProvenance(array $provenance): array
    {
        $refuse = fn () => new InvalidArgumentException('Password reset audit provenance must be the approved console provenance.');
        if (array_keys($provenance) !== ['console'] || ! is_array($provenance['console'])) {
            throw $refuse();
        }
        $console = $provenance['console'];
        $keys = array_keys($console);
        sort($keys);
        if ($keys !== ['command', 'host', 'operator_identity', 'os_account']) {
            throw $refuse();
        }
        if (! is_string($console['command']) || ! in_array($console['command'], self::APPROVED_COMMANDS, true)
            || $console['operator_identity'] !== self::OPERATOR_IDENTITY) {
            throw $refuse();
        }
        foreach (['os_account', 'host'] as $field) {
            $value = $console[$field];
            if ($value !== null && (! is_string($value) || preg_match(self::PROVENANCE_VALUE_PATTERN, $value) !== 1)) {
                throw $refuse();
            }
        }

        return [
            'command' => $console['command'],
            'operator_identity' => self::OPERATOR_IDENTITY,
            'os_account' => $console['os_account'],
            'host' => $console['host'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function assertNoSensitiveKeys(array $values): void
    {
        foreach ($values as $key => $value) {
            $name = strtolower((string) $key);
            foreach (self::FORBIDDEN_KEY_FRAGMENTS as $fragment) {
                if (str_contains($name, $fragment)) {
                    throw new InvalidArgumentException('Password reset audit context must not contain secret fields.');
                }
            }
            if (is_array($value)) {
                self::assertNoSensitiveKeys($value);
            }
        }
    }

    /**
     * Supplementary: no recorded string looks like a password hash, SCRAM
     * verifier or token.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function assertNoSecretValues(array $values): void
    {
        array_walk_recursive($values, function (mixed $value): void {
            if (! is_string($value)) {
                return;
            }
            foreach (self::SECRET_VALUE_PATTERNS as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    throw new InvalidArgumentException('Password reset audit context must not contain secret values.');
                }
            }
        });
    }

    /**
     * For the T1D-3 writer: refuse when any given secret (plaintext, hash or
     * token) appears anywhere in the attributes, before they are inserted.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function assertSecretsAbsent(array $attributes, string ...$secrets): void
    {
        $encoded = (string) json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach ($secrets as $secret) {
            if ($secret !== '' && (str_contains($encoded, $secret) || str_contains(serialize($attributes), $secret))) {
                throw new InvalidArgumentException('Password reset audit attributes must not contain secret values.');
            }
        }
    }

    private static function isUlid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::ULID_PATTERN, $value) === 1;
    }
}
