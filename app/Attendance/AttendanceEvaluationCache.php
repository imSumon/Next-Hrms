<?php

namespace App\Attendance;

/**
 * In-memory lookups shared by the day evaluations of ONE read-only freshness
 * check. Each check creates its own instance and registers it only while it
 * runs; afterwards the previous registration (normally none) is restored, so
 * the next check, every calculation and every other request read the
 * database again. Nothing is static, persistent or shared across requests.
 *
 * Only inputs that are stable while the check runs are cached: the company
 * policy, employee membership, calendar day classification, shift versions and
 * resolved schedules. Punches, leave, missing-punch requests, corrections and
 * pending items are never cached. Keys always start with the company id and
 * include every date dimension, so effective-dated rows are respected. A
 * lookup that fails is not cached and is repeated exactly as before.
 *
 * Authoritative use is under finalize's exclusive company period lock, which
 * every attendance input writer takes shared, so cached inputs cannot change
 * during the check. A caller without that lock gets an advisory result only.
 */
final class AttendanceEvaluationCache
{
    /** @var array<string, mixed> */
    private array $values = [];

    public static function active(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    /**
     * Runs $work with this instance registered, then restores what was there
     * before, even when $work throws.
     *
     * @template T
     *
     * @param  callable(self): T  $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $container = app();
        $previous = $container->bound(self::class) ? $container->make(self::class) : null;
        $container->instance(self::class, $this);
        try {
            return $work($this);
        } finally {
            if ($previous instanceof self) {
                $container->instance(self::class, $previous);
            } else {
                $container->forgetInstance(self::class);
            }
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $load
     * @return T
     */
    public function remember(string $key, callable $load): mixed
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $value = $load();
        $this->values[$key] = $value;

        return $value;
    }

    public function forgetPrefix(string $prefix): void
    {
        foreach (array_keys($this->values) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->values[$key]);
            }
        }
    }

    public function count(): int
    {
        return count($this->values);
    }
}
