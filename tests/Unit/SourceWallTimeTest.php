<?php

namespace Tests\Unit;

use App\Punch\SourceWallTime;
use PHPUnit\Framework\TestCase;

class SourceWallTimeTest extends TestCase
{
    public function test_dhaka_wall_time_becomes_an_exact_offset_instant(): void
    {
        $this->assertSame('2026-10-01T07:57:16+06:00', SourceWallTime::toInstant('2026-10-01 07:57:16', 'Asia/Dhaka'));
        $this->assertSame('2026-10-01T23:59:59+06:00', SourceWallTime::toInstant('2026-10-01 23:59:59', 'Asia/Dhaka'));
        $this->assertSame('2026-10-02T00:00:00+06:00', SourceWallTime::toInstant(' 2026-10-02 00:00:00 ', 'Asia/Dhaka'));
    }

    public function test_disabled_or_invalid_input_is_refused_not_guessed(): void
    {
        $this->assertNull(SourceWallTime::toInstant('2026-10-01 07:57:16', null));
        $this->assertNull(SourceWallTime::toInstant('2026-10-01 07:57:16', ''));
        $this->assertNull(SourceWallTime::toInstant('2026-10-01 07:57:16', 'Mars/Base'));
        $this->assertNull(SourceWallTime::toInstant(null, 'Asia/Dhaka'));
        $this->assertNull(SourceWallTime::toInstant('2026-09-02 25:61:00', 'Asia/Dhaka'));
        $this->assertNull(SourceWallTime::toInstant('2026-02-30 08:00:00', 'Asia/Dhaka'));
        $this->assertNull(SourceWallTime::toInstant('2026-10-01T07:57:16+08:00', 'Asia/Dhaka'));
        $this->assertNull(SourceWallTime::toInstant('2026-10-01 07:57', 'Asia/Dhaka'));
    }

    public function test_a_time_skipped_by_daylight_saving_is_refused(): void
    {
        // Asia/Dhaka has no DST today; the guard matters for any other configured zone.
        $this->assertNull(SourceWallTime::toInstant('2026-03-29 01:30:00', 'Europe/London'));
        $this->assertSame('2026-03-29T03:30:00+01:00', SourceWallTime::toInstant('2026-03-29 03:30:00', 'Europe/London'));
    }
}
