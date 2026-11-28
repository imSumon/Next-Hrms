<?php

namespace Tests\Unit;

use App\Audit\ConsoleProvenance;
use App\Audit\UserPasswordResetAudit;
use App\Models\AuditEvent;
use App\Models\CompanyMembership;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * PAY-M1c-T1D-1S / T1D-2S (L5): the user_password_reset audit action. Only
 * in-memory models are built; nothing is saved and no database is used.
 */
class UserPasswordResetAuditTest extends TestCase
{
    private const MEMBERSHIP = '01JBCDEFGHJKMNPQRSTVWXYZ01';

    private const USER = '01JBCDEFGHJKMNPQRSTVWXYZ02';

    private const COMPANY = '01JBCDEFGHJKMNPQRSTVWXYZ03';

    private const OPERATOR_USER = '01JBCDEFGHJKMNPQRSTVWXYZ04';

    private const COMMAND = 'hrms:uat-reset-user-password';

    private function membership(string $id = self::MEMBERSHIP, string $userId = self::USER, string $companyId = self::COMPANY): CompanyMembership
    {
        return (new CompanyMembership)->forceFill(['id' => $id, 'user_id' => $userId, 'company_id' => $companyId, 'status' => 'active']);
    }

    /**
     * @return array<string, mixed>
     */
    private function provenance(array $console = []): array
    {
        return ['console' => array_replace([
            'command' => self::COMMAND,
            'operator_identity' => 'unauthenticated_console',
            'os_account' => 'uat-operator',
            'host' => 'UAT-HOST-01',
        ], $console)];
    }

    private function attributes(
        ?CompanyMembership $membership = null,
        ?array $provenance = null,
        string $reasonCode = 'uat_credential_rotation',
        string $gate = 'PAY-M1c-T1D-3',
        ?string $actingUserId = null,
    ): array {
        return UserPasswordResetAudit::attributes(
            $membership ?? $this->membership(),
            $actingUserId,
            $reasonCode,
            $gate,
            $provenance ?? $this->provenance(),
            CarbonImmutable::parse('2026-11-28 10:00:00', 'UTC'),
        );
    }

    private function assertRejected(callable $build, string $message, string $label = ''): void
    {
        try {
            $build();
            $this->fail('Expected rejection: '.$label);
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage(), $label);
        }
    }

    public function test_the_dedicated_action_exists_with_a_label(): void
    {
        $this->assertSame('user_password_reset', AuditEvent::ACTION_USER_PASSWORD_RESET);
        $event = (new AuditEvent)->forceFill(['action_kind' => AuditEvent::ACTION_USER_PASSWORD_RESET]);
        $this->assertSame('User password reset', $event->actionLabel());
    }

    public function test_the_event_records_only_allowlisted_typed_fields(): void
    {
        $attributes = $this->attributes();

        $this->assertSame(self::COMPANY, $attributes['company_id']);
        $this->assertSame(AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, $attributes['subject_kind']);
        $this->assertSame(self::MEMBERSHIP, $attributes['subject_id']);
        $this->assertSame(AuditEvent::ACTION_USER_PASSWORD_RESET, $attributes['action_kind']);
        $this->assertNull($attributes['acting_user_id']);
        $this->assertNull($attributes['previous_value']);
        $this->assertSame('uat_credential_rotation (PAY-M1c-T1D-3)', $attributes['reason']);
        $this->assertSame([
            'user_id' => self::USER,
            'company_id' => self::COMPANY,
            'membership_id' => self::MEMBERSHIP,
            'console' => [
                'command' => self::COMMAND,
                'operator_identity' => 'unauthenticated_console',
                'os_account' => 'uat-operator',
                'host' => 'UAT-HOST-01',
            ],
        ], $attributes['new_value']);
        $this->assertSame([], array_diff(array_keys($attributes), (new AuditEvent)->getFillable()));
    }

    public function test_an_acting_user_must_be_a_ulid(): void
    {
        $this->assertSame(self::OPERATOR_USER, $this->attributes(actingUserId: self::OPERATOR_USER)['acting_user_id']);
        foreach (['', '   ', '01usera', '01JBCDEFGHJKMNPQRSTVWXYZ0', '01JBCDEFGHJKMNPQRSTVWXYZ0I', 'operator@example'] as $value) {
            $this->assertRejected(fn () => $this->attributes(actingUserId: $value), 'The acting user id must be null or a user id.', $value);
        }
    }

    public function test_membership_user_and_company_ids_must_be_ulids(): void
    {
        foreach ([
            [self::MEMBERSHIP, self::USER, ''],
            ['01MEMBERSHIPA', self::USER, self::COMPANY],
            [self::MEMBERSHIP, 'user-1', self::COMPANY],
            [self::MEMBERSHIP, self::USER, strtolower(self::COMPANY)],
        ] as [$membership, $user, $company]) {
            $this->assertRejected(fn () => $this->attributes($this->membership($membership, $user, $company)), 'A password reset audit needs an existing company membership.', $membership.'/'.$user.'/'.$company);
        }
    }

    public function test_only_approved_reason_codes_and_gate_references_are_accepted(): void
    {
        foreach (UserPasswordResetAudit::REASON_CODES as $code) {
            $this->assertStringStartsWith($code.' (', $this->attributes(reasonCode: $code)['reason']);
        }
        foreach (['', 'PAY-M1c guarded UAT password reset', 'uat_credential_rotation ', 'UAT_CREDENTIAL_ROTATION', 'other'] as $code) {
            $this->assertRejected(fn () => $this->attributes(reasonCode: $code), 'A password reset audit needs an approved reason code.', $code);
        }
        foreach (['PAY-M1c-T1D-2S', 'PAY-M1c-T1D-3', 'PAY-M1c-T1D-3-R1'] as $gate) {
            $this->assertSame('uat_credential_rotation ('.$gate.')', $this->attributes(gate: $gate)['reason']);
        }
        foreach (['', 'T1D-3', 'PAY-M1c-', 'pay-m1c-t1d-3', 'PAY-M1c-T1D-3 extra text', "PAY-M1c-T1D-3\n", 'PAY-M1c-T1D-3)'] as $gate) {
            $this->assertRejected(fn () => $this->attributes(gate: $gate), 'A password reset audit needs a valid gate reference.', $gate);
        }
    }

    public function test_provenance_must_be_exactly_the_approved_console_structure(): void
    {
        $message = 'Password reset audit provenance must be the approved console provenance.';
        $cases = [
            'empty' => [],
            'extra top-level key' => $this->provenance() + ['note' => 'free text'],
            'console not an array' => ['console' => 'hrms:uat-reset-user-password'],
            'missing host' => ['console' => array_diff_key($this->provenance()['console'], ['host' => true])],
            'extra console key' => ['console' => $this->provenance()['console'] + ['comment' => 'free text']],
            'nested payload' => $this->provenance(['host' => ['nested' => 'UAT-HOST-01']]),
            'unapproved command' => $this->provenance(['command' => 'hrms:provision-dev-user']),
            'command not a string' => $this->provenance(['command' => 123]),
            'claimed identity' => $this->provenance(['operator_identity' => 'admin@example.com']),
            'free-text account' => $this->provenance(['os_account' => 'reset because the user asked']),
            'account with markup' => $this->provenance(['os_account' => '<script>']),
            'over-long host' => $this->provenance(['host' => str_repeat('h', 65)]),
            'integer host' => $this->provenance(['host' => 42]),
        ];
        foreach ($cases as $label => $provenance) {
            $this->assertRejected(fn () => $this->attributes(provenance: $provenance), $message, $label);
        }

        $this->assertNull($this->attributes(provenance: $this->provenance(['os_account' => null, 'host' => null]))['new_value']['console']['host']);
        // PAY-M1c-T1D-2S-F1 (F7): the real ConsoleProvenance shape is checked without its machine-dependent
        // account and host values; the accepted values come from deterministic fixtures.
        $real = ConsoleProvenance::context(self::COMMAND);
        $this->assertSame(['console'], array_keys($real));
        $keys = array_keys($real['console']);
        sort($keys);
        $this->assertSame(['command', 'host', 'operator_identity', 'os_account'], $keys);
        $this->assertSame(self::COMMAND, $real['console']['command']);
        $this->assertSame(UserPasswordResetAudit::OPERATOR_IDENTITY, $real['console']['operator_identity']);
        $fixture = ['console' => array_replace($real['console'], ['os_account' => 'uat-operator', 'host' => 'UAT-HOST-01'])];
        $this->assertSame(self::COMMAND, $this->attributes(provenance: $fixture)['new_value']['console']['command']);
    }

    public function test_provenance_with_secret_fields_is_rejected(): void
    {
        foreach ([
            ['password' => 'x'],
            ['console' => ['remember_token' => 'x']],
            ['new_password_hash' => 'x'],
            ['context' => ['nested' => ['Secret' => 'x']]],
            ['console' => $this->provenance()['console'] + ['credential' => 'x']],
        ] as $provenance) {
            $this->assertRejected(fn () => $this->attributes(provenance: $provenance), 'Password reset audit context must not contain secret fields.');
        }
    }

    public function test_secret_looking_values_are_rejected_as_supplementary_protection(): void
    {
        foreach ([
            '$2y$12$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234',
            '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$hash',
            'SCRAM-SHA-256$4096:salt$stored:server',
            str_repeat('a1B2', 10),
        ] as $value) {
            $this->assertRejected(fn () => UserPasswordResetAudit::assertNoSecretValues(['console' => ['host' => $value]]), 'Password reset audit context must not contain secret values.', $value);
        }
        UserPasswordResetAudit::assertNoSecretValues($this->attributes()['new_value']);
        $this->addToAssertionCount(1);
    }

    public function test_no_password_hash_or_token_field_or_value_is_ever_recorded(): void
    {
        $attributes = $this->attributes();
        $keys = [];
        array_walk_recursive($attributes['new_value'], function ($value, $key) use (&$keys): void {
            $keys[] = strtolower((string) $key);
        });
        $keys = array_merge($keys, array_map('strtolower', array_keys($attributes)), array_map('strtolower', array_keys($attributes['new_value'])));

        foreach ($keys as $key) {
            foreach (['password', 'remember', 'token', 'hash', 'secret'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $key);
            }
        }
        $this->assertStringNotContainsString('$2y$', (string) json_encode($attributes));
        $this->assertArrayNotHasKey('password', $attributes['new_value']);
        $this->assertArrayNotHasKey('remember_token', $attributes['new_value']);
    }

    public function test_the_writer_check_refuses_attributes_containing_a_given_secret(): void
    {
        $attributes = $this->attributes();
        UserPasswordResetAudit::assertSecretsAbsent($attributes, 'Plain-Text-Password-1', '$2y$12$notpresent');
        $this->addToAssertionCount(1);

        $leaked = $attributes;
        $leaked['new_value']['console']['host'] = 'Plain-Text-Password-1';
        $this->assertRejected(fn () => UserPasswordResetAudit::assertSecretsAbsent($leaked, 'Plain-Text-Password-1'), 'Password reset audit attributes must not contain secret values.');
    }

    public function test_three_accounts_with_four_memberships_produce_four_events(): void
    {
        $memberships = [
            $this->membership('01JBCDEFGHJKMNPQRSTVWXYZM1', '01JBCDEFGHJKMNPQRSTVWXYZA1', '01JBCDEFGHJKMNPQRSTVWXYZCA'),
            $this->membership('01JBCDEFGHJKMNPQRSTVWXYZM2', '01JBCDEFGHJKMNPQRSTVWXYZA2', '01JBCDEFGHJKMNPQRSTVWXYZCA'),
            $this->membership('01JBCDEFGHJKMNPQRSTVWXYZM3', '01JBCDEFGHJKMNPQRSTVWXYZA2', '01JBCDEFGHJKMNPQRSTVWXYZCB'),
            $this->membership('01JBCDEFGHJKMNPQRSTVWXYZM4', '01JBCDEFGHJKMNPQRSTVWXYZA3', '01JBCDEFGHJKMNPQRSTVWXYZCA'),
        ];

        $events = array_map(fn (CompanyMembership $membership) => $this->attributes($membership), $memberships);

        $this->assertCount(4, $events);
        $this->assertCount(4, array_unique(array_column($events, 'subject_id')));
        $this->assertCount(3, array_unique(array_map(fn (array $event) => $event['new_value']['user_id'], $events)));
        $this->assertCount(2, array_unique(array_column($events, 'company_id')));
    }
}
