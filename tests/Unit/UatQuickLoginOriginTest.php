<?php

namespace Tests\Unit;

use App\Uat\UatQuickLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * M1-COMMON-ACCESS (D-LOCAL-01): quick-login Host/Origin allowlist.
 * Pure function test: no application boot, no database.
 */
class UatQuickLoginOriginTest extends TestCase
{
    private const CANONICAL = ['127.0.0.1:8784' => 'http://127.0.0.1:8784'];

    private static function loopback(): callable
    {
        return static fn (string $host): string => '127.0.0.1';
    }

    public function test_only_the_canonical_loopback_origin_without_configuration(): void
    {
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins('', self::loopback()));
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins(' , ', self::loopback()));
    }

    public function test_a_loopback_https_local_domain_is_paired_with_its_exact_host(): void
    {
        $this->assertSame(
            self::CANONICAL + ['next-hrms.dev' => 'https://next-hrms.dev'],
            UatQuickLogin::allowedOrigins('https://next-hrms.dev', self::loopback()),
        );
    }

    public function test_a_domain_that_does_not_resolve_to_loopback_is_refused(): void
    {
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins('https://next-hrms.dev', static fn (string $host): string => '203.0.113.10'));
        // gethostbyname returns the name itself when it cannot resolve it.
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins('https://next-hrms.dev', static fn (string $host): string => $host));
    }

    #[DataProvider('malformedOrigins')]
    public function test_malformed_values_drop_every_extra_origin(string $configured): void
    {
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins($configured, self::loopback()));
    }

    public static function malformedOrigins(): array
    {
        return [
            'plain http' => ['http://next-hrms.dev'],
            'port' => ['https://next-hrms.dev:8443'],
            'path' => ['https://next-hrms.dev/'],
            'user info' => ['https://user@next-hrms.dev'],
            'ip literal' => ['https://127.0.0.1'],
            'single label' => ['https://localhost'],
            'wildcard' => ['https://*.dev'],
            'uppercase' => ['https://NEXT-HRMS.dev'],
            'trailing newline' => ["https://next-hrms.dev\n"."https://evil.example"],
            'one bad among good' => ['https://next-hrms.dev,https://other.dev:1'],
            'too long' => ['https://'.str_repeat('a.', 100).'dev'],
        ];
    }

    public function test_resolver_failure_fails_closed(): void
    {
        $this->assertSame(self::CANONICAL, UatQuickLogin::allowedOrigins('https://next-hrms.dev', static function (string $host): string {
            throw new \RuntimeException('resolver unavailable');
        }));
    }
}
