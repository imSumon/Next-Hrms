<?php

namespace App\Attendance;

/**
 * ATT-SYNC-03: source-specific import authorization for the shared legacy all_att_log.
 *
 * Rows are classified by what the two legacy relays write (knowledge file 16):
 *  - geo:       company alias set, location present, balid (GEO id) present  (vlog/geo.php)
 *  - biometric: company empty, device area set, balid (UTime id) present     (vlog/index.php)
 *  - unknown:   anything else; never imported.
 *
 * Each kind has its own approved time basis (IANA zone of the stored wall time); null means
 * not approved and the kind is blocked. Unknown has no basis. A GEO row is also blocked when
 * its company alias does not map to the company that holds the card.
 */
class DeviceSourceAuthorization
{
    public const GEO = 'geo';

    public const BIOMETRIC = 'biometric';

    public const UNKNOWN = 'unknown';

    /**
     * @param  array{company?: ?string, area?: ?string, balid?: ?string, has_location?: bool}  $row
     */
    public static function classify(array $row): string
    {
        $company = trim((string) ($row['company'] ?? ''));
        $area = trim((string) ($row['area'] ?? ''));
        $balid = trim((string) ($row['balid'] ?? ''));
        $hasLocation = (bool) ($row['has_location'] ?? false);

        return match (true) {
            $balid === '' => self::UNKNOWN,
            $company !== '' && $hasLocation => self::GEO,
            $company === '' && $area !== '' && ! $hasLocation => self::BIOMETRIC,
            default => self::UNKNOWN,
        };
    }

    /** Approved IANA zone for a kind, or null when the kind is not approved. */
    public function basis(string $kind): ?string
    {
        if (! in_array($kind, [self::GEO, self::BIOMETRIC], true)) {
            return null;
        }
        $zone = config('attendance.device_log.time_basis.'.$kind);
        if (! is_string($zone) || trim($zone) === '') {
            return null;
        }
        try {
            new \DateTimeZone(trim($zone));
        } catch (\Throwable) {
            return null; // an invalid zone never authorizes anything
        }

        return trim($zone);
    }

    /**
     * @return array{geo: ?string, biometric: ?string}
     */
    public function bases(): array
    {
        return [self::GEO => $this->basis(self::GEO), self::BIOMETRIC => $this->basis(self::BIOMETRIC)];
    }

    public function anyApproved(): bool
    {
        return array_filter($this->bases()) !== [];
    }

    /** The UI "Sync now" switch; separate from the time bases (controlled first import first). */
    public function manualSyncEnabled(): bool
    {
        return (bool) config('attendance.device_log.manual_sync_enabled', false);
    }

    /** NREE company id configured for a legacy GEO company alias, or null. */
    public function companyForGeoAlias(?string $alias): ?string
    {
        $alias = strtolower(trim((string) $alias));
        if ($alias === '') {
            return null;
        }
        foreach (explode(',', (string) config('attendance.device_log.geo_company_aliases', '')) as $pair) {
            [$key, $companyId] = array_pad(explode('=', $pair, 2), 2, '');
            if (strtolower(trim($key)) === $alias && trim($companyId) !== '') {
                return trim($companyId);
            }
        }

        return null;
    }
}
