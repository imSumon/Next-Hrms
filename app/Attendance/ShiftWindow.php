<?php

namespace App\Attendance;

use App\Models\AttendancePunchWindowDefault;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The punch window of one shift version on one work date. Precedence
 * (ATT-WINDOW-02B-1): with a margin set, the window runs from start minus the
 * before-margin to end plus the after-margin; otherwise the company default in
 * force on the date applies; without either the original behaviour holds: a
 * shift crossing midnight uses its exact start and end, any other shift uses
 * the whole calendar day. Imported legacy roster windows never reach this
 * class. Both boundaries are inclusive.
 */
final class ShiftWindow
{
    /**
     * @return array{from: Carbon, to: Carbon, shift_start: Carbon, shift_end: Carbon}
     */
    public static function bounds(Carbon $date, ShiftVersion $version, \DateTimeZone $zone, ?AttendancePunchWindowDefault $default = null): array
    {
        $shiftStart = Carbon::parse($date->toDateString().' '.self::clock($version->start_time), $zone);
        $shiftEnd = Carbon::parse($date->toDateString().' '.self::clock($version->end_time), $zone);
        if ($version->crosses_midnight) {
            $shiftEnd->addDay();
        }
        if (self::hasMargins($version)) {
            return [
                'from' => $shiftStart->copy()->subMinutes((int) $version->punch_before_start_minutes),
                'to' => $shiftEnd->copy()->addMinutes((int) $version->punch_after_end_minutes),
                'shift_start' => $shiftStart,
                'shift_end' => $shiftEnd,
            ];
        }
        if ($default !== null) {
            $from = Carbon::parse($date->toDateString().' '.self::clock($default->opens_at), $zone);
            $to = Carbon::parse($date->toDateString().' '.self::clock($default->closes_at), $zone);
            if ($default->closes_next_day) {
                $to->addDay();
            }

            return ['from' => $from, 'to' => $to, 'shift_start' => $shiftStart, 'shift_end' => $shiftEnd];
        }
        if ($version->crosses_midnight) {
            return ['from' => $shiftStart->copy(), 'to' => $shiftEnd->copy(), 'shift_start' => $shiftStart, 'shift_end' => $shiftEnd];
        }

        return [
            'from' => Carbon::parse($date->toDateString().' 00:00:00', $zone),
            'to' => Carbon::parse($date->toDateString().' 23:59:59', $zone),
            'shift_start' => $shiftStart,
            'shift_end' => $shiftEnd,
        ];
    }

    public static function hasMargins(ShiftVersion $version): bool
    {
        return $version->punch_before_start_minutes !== null || $version->punch_after_end_minutes !== null;
    }

    /**
     * Whether the whole shift span lies inside the company default window,
     * measured in seconds from 00:00 of the attendance date (B4).
     */
    public static function coversSpan(ShiftVersion $version, AttendancePunchWindowDefault $default): bool
    {
        $opens = self::seconds($default->opens_at);
        $closes = self::seconds($default->closes_at) + ($default->closes_next_day ? 86400 : 0);
        $start = self::seconds($version->start_time);
        $end = self::seconds($version->end_time) + ($version->crosses_midnight ? 86400 : 0);

        return $opens <= $start && $end <= $closes;
    }

    private static function seconds(mixed $time): int
    {
        [$hours, $minutes, $seconds] = array_map('intval', explode(':', self::clock($time)));

        return $hours * 3600 + $minutes * 60 + $seconds;
    }

    private static function clock(mixed $time): string
    {
        $text = $time instanceof \DateTimeInterface ? $time->format('H:i:s') : (string) $time;
        if (preg_match('/(\d{2}:\d{2}:\d{2})/', $text, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/^(\d{2}:\d{2})$/', $text, $match) === 1) {
            return $match[1].':00';
        }

        throw ValidationException::withMessages([
            'shift_id' => 'The shift version has no clock time.',
        ]);
    }
}
