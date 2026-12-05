<?php

namespace App\Punch;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * ATT-SYNC-01 / D-SYNC-03 (proposed): converts a naive source wall time
 * (`Y-m-d H:i:s`, as stored in legacy all_att_log.date) into an offset-aware
 * instant in an explicitly named IANA time zone. Strict: anything that is not
 * an exact, existing local time in that zone (bad format, impossible values,
 * a daylight-saving gap) is refused rather than guessed.
 */
final class SourceWallTime
{
    public static function toInstant(?string $wallTime, ?string $timezone): ?string
    {
        if ($wallTime === null || $timezone === null || trim($timezone) === '') {
            return null;
        }
        $wall = trim($wallTime);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $wall) !== 1) {
            return null;
        }
        try {
            $zone = new DateTimeZone(trim($timezone));
        } catch (Throwable) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $zone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        // Round trip: rejects normalised overflow and times skipped by a DST change.
        if ($parsed->format('Y-m-d H:i:s') !== $wall) {
            return null;
        }

        return $parsed->format('Y-m-d\TH:i:sP');
    }
}
