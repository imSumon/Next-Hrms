<?php

namespace App\Attendance;

use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchIdentity;
use App\Punch\DeviceEventIngestion;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Classifies legacy device-log rows for one company without writing anything.
 * A card maps only through an identity the company already holds; nothing is
 * inferred from the shared log, which has no company column.
 */
class DeviceLogPreview
{
    public const IMPORTABLE = 'importable';

    public const ALREADY_RECORDED = 'already_recorded';


    public const UNMAPPED = 'unmapped';

    public const AMBIGUOUS = 'ambiguous';

    public const INVALID_TIMESTAMP = 'invalid_timestamp';

    public const INVALID_IDENTITY = 'invalid_identity';

    public const INVALID_SOURCE_EVENT = 'invalid_source_event';

    /** ATT-SYNC-03: blocked because the row's source kind has no approved time basis. */
    public const TIME_BASIS_UNAPPROVED = 'time_basis_unapproved';

    /** ATT-SYNC-03: blocked because the row is neither a GEO nor a biometric relay row. */
    public const UNKNOWN_SOURCE = 'unknown_source';

    /** ATT-SYNC-03: blocked because the GEO company alias does not map to the card's company. */
    public const GEO_COMPANY_MISMATCH = 'geo_company_mismatch';

    /** @var list<string> */
    public const BLOCKED = [self::TIME_BASIS_UNAPPROVED, self::UNKNOWN_SOURCE, self::GEO_COMPANY_MISMATCH];

    /**
     * Decisions that keep the preview from storing anything.
     *
     * @var list<string>
     */
    public const BLOCKING_DECISIONS = [
        'Confirm that all_att_log.date is wall-clock time in the company attendance policy timezone. The column stores no zone.',
        'Name who registers card numbers under Card identities for each company, and which company card map is the evidence.',
        'Live read-only access is limited to the dedicated all_att_log account through the SSH tunnel (D-SYNC-04). Imports stay disabled until D-SYNC-03 and the pilot setup are approved.',
    ];

    public function __construct(private DeviceLogSource $source, private AttendanceDayProcessor $processor, private DeviceSourceAuthorization $authorization) {}

    /**
     * @param  list<string>|null  $sourceEventIds  ATT-SYNC-03: optional narrowing to these rows (controlled runs)
     * @return array<string, mixed>
     */
    public function build(string $companyId, string $fromDate, string $toDate, ?array $sourceEventIds = null): array
    {
        app(AttendancePeriodReport::class)->assertRange($fromDate, $toDate);
        if (Carbon::parse($fromDate)->diffInDays(Carbon::parse($toDate)) > 31) {
            throw ValidationException::withMessages(['to' => 'Preview at most 31 days at a time.']);
        }
        $policy = $this->processor->policy($companyId);
        $zone = new \DateTimeZone($policy->timezone);
        $limit = max(1, (int) config('attendance.device_log.max_rows'));
        $cards = PunchIdentity::query()->where('company_id', $companyId)->pluck('identity_value')
            ->map(fn ($value): string => trim((string) $value))->filter()->unique()->values()->all();
        $read = $this->source->read($fromDate.' 00:00:00', $toDate.' 23:59:59', $limit, $cards);
        if ($sourceEventIds !== null) {
            $only = array_flip($sourceEventIds);
            $read['rows'] = array_values(array_filter($read['rows'], fn (array $row): bool => isset($only[DeviceEventIngestion::sourceEventPrefix().$row['id']])));
        }
        $bases = $this->authorization->bases();
        $now = now()->utc();
        $sourceName = (string) config('attendance.device_log.source_name');

        $codes = collect($read['rows'])->pluck('emp_code')->map(fn (?string $code): string => trim((string) $code))->filter()->unique()->values();
        $identities = PunchIdentity::query()
            ->where('company_id', $companyId)
            ->whereIn('identity_value', $codes)
            ->get()
            ->groupBy('identity_value');
        $elsewhere = PunchIdentity::query()
            ->where('company_id', '!=', $companyId)
            ->whereIn('identity_value', $codes)
            ->get()
            ->groupBy('identity_value');
        $employees = Employee::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $identities->flatten()->pluck('employee_id')->unique())
            ->get()
            ->keyBy('id');
        $recorded = PunchEvent::query()
            ->where('company_id', $companyId)
            ->where('source_name', $sourceName)
            ->whereIn('source_event_id', collect($read['rows'])->map(fn (array $row): ?string => DeviceEventIngestion::sourceEventIdFromRowId($row['id']))->filter())
            ->pluck('source_event_id')
            ->flip();

        $rows = [];
        $counts = array_fill_keys([self::IMPORTABLE, self::ALREADY_RECORDED, self::UNMAPPED, self::AMBIGUOUS, self::INVALID_TIMESTAMP, self::INVALID_IDENTITY, self::INVALID_SOURCE_EVENT, self::TIME_BASIS_UNAPPROVED, self::UNKNOWN_SOURCE, self::GEO_COMPANY_MISMATCH], 0);
        foreach ($read['rows'] as $row) {
            $code = trim((string) $row['emp_code']);
            $sourceEventId = DeviceEventIngestion::sourceEventIdFromRowId($row['id']);
            $line = [
                'source_event_id' => $sourceEventId ?? DeviceEventIngestion::sourceEventPrefix().$row['id'],
                'source_wall_time' => $row['date'],
                'event_at' => null,
                'identity_value' => $code === '' ? null : $code,
                'employee_id' => null,
                'employee_code' => null,
                'source_area' => $row['area'],
                'source_kind' => $kind = DeviceSourceAuthorization::classify($row),
                'source_company_alias' => $kind === DeviceSourceAuthorization::GEO ? trim((string) ($row['company'] ?? '')) : null,
                'time_basis' => $bases[$kind] ?? null,
            ];
            $instant = $this->instant($row['date'], $zone);
            [$outcome, $message] = match (true) {
                $sourceEventId === null => [self::INVALID_SOURCE_EVENT, 'The source event id must be all_att_log:{id} where {id} is a positive integer with no leading zeros.'],
                $code === '' => [self::INVALID_IDENTITY, 'The source row has no card number.'],
                $instant === null => [self::INVALID_TIMESTAMP, 'The source time cannot be read as a date and time.'],
                $instant->greaterThan($now) => [self::INVALID_TIMESTAMP, 'The source time is later than now.'],
                default => [null, null],
            };
            if ($outcome === null) {
                $line['event_at'] = $instant->toIso8601String();
                $covering = ($identities->get($code) ?? collect())->filter(fn (PunchIdentity $identity): bool => $this->covers($identity, $instant));
                $coveringElsewhere = ($elsewhere->get($code) ?? collect())->filter(fn (PunchIdentity $identity): bool => $this->covers($identity, $instant));
                if ($covering->pluck('employee_id')->unique()->count() > 1) {
                    [$outcome, $message] = [self::AMBIGUOUS, 'This card is active for more than one employee in this company at that time. Review it under Card identities and end the mapping that does not apply.'];
                } elseif ($covering->isNotEmpty() && $coveringElsewhere->isNotEmpty()) {
                    [$outcome, $message] = [self::AMBIGUOUS, 'This card is also registered in another company. The shared log has no company column, so the row cannot be attributed until only one company holds the card at that time.'];
                } elseif ($covering->isEmpty()) {
                    [$outcome, $message] = [self::UNMAPPED, 'No punch identity in this company holds this card at that time. Register the card under Card identities if it belongs to an employee of this company.'];
                } else {
                    $identity = $covering->first();
                    $employee = $employees->get($identity->employee_id);
                    $line['employee_id'] = $identity->employee_id;
                    $line['employee_code'] = $employee?->employee_code;
                    if ($recorded->has($sourceEventId)) {
                        [$outcome, $message] = [self::ALREADY_RECORDED, 'This source row is already a punch event in this company.'];
                    } elseif ($this->sameTimeEventExists($companyId, $code, $instant)) {
                        // PUNCH-CONF-002 (revised): kept as a distinct event; reported, not refused.
                        [$outcome, $message] = [self::IMPORTABLE, 'Same instant as a punch already recorded for this card from another source row. It is kept as a distinct event; near-duplicates are handled only during calculation.'];
                    } else {
                        [$outcome, $message] = [self::IMPORTABLE, null];
                    }
                    if ($outcome === self::IMPORTABLE) {
                        [$outcome, $message] = $this->authorize($line, $companyId) ?? [$outcome, $message];
                    }
                }
            }
            $counts[$outcome]++;
            $rows[] = $line + ['outcome' => $outcome, 'message' => $message];
        }

        return [
            'source' => $this->source->describe(),
            'from' => $fromDate,
            'to' => $toDate,
            'time_basis' => 'Source wall time read in the company attendance policy timezone '.$policy->timezone.'.',
            'row_count' => count($rows),
            'truncated' => $read['truncated'],
            'max_rows' => $limit,
            'counts' => $counts,
            'rows' => $rows,
            'writes_enabled' => false,
            'scope' => [
                'registered_cards' => count($cards),
                'rule' => 'Only rows whose card is registered to this company under Card identities are read. Device area never determines company ownership. Rows of unregistered cards are not read or shown; a card held by another company at that time is reported as ambiguous and refused.',
            ],
            'freshness' => $this->freshness($zone, $rows),
            'blocking_decisions' => self::BLOCKING_DECISIONS,
        ];
    }

    /**
     * ATT-SYNC-03: the source gate for an otherwise importable row; null when it may be imported.
     *
     * @param  array<string, mixed>  $line
     * @return array{0: string, 1: string}|null
     */
    private function authorize(array $line, string $companyId): ?array
    {
        $kind = $line['source_kind'];
        if ($kind === DeviceSourceAuthorization::UNKNOWN) {
            return [self::UNKNOWN_SOURCE, 'This row is neither a GEO check-in nor a biometric device punch. Unknown source rows are never imported.'];
        }
        if ($kind === DeviceSourceAuthorization::GEO && $this->authorization->companyForGeoAlias($line['source_company_alias']) !== $companyId) {
            return [self::GEO_COMPANY_MISMATCH, 'The GEO company alias "'.$line['source_company_alias'].'" does not belong to the company that holds this card. The row is blocked.'];
        }
        if ($line['time_basis'] === null) {
            return [self::TIME_BASIS_UNAPPROVED, $kind === DeviceSourceAuthorization::GEO
                ? 'The GEO time basis is not approved. The row is kept and will be offered again once it is approved.'
                : 'The biometric time basis (D-SYNC-03) is not approved. The row is kept and will be offered again once it is approved.'];
        }

        return null;
    }

    /**
     * ATT-SYNC-02: freshness alone, for the dashboard status (no rows are read).
     *
     * @return array<string, mixed>
     */
    public function sourceFreshness(string $companyId): array
    {
        return $this->freshness(new \DateTimeZone($this->processor->policy($companyId)->timezone), []);
    }

    /**
     * ATT-SYNC-01 rule 8: the legacy relay is polled and can lag; never present it as real time.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function freshness(\DateTimeZone $zone, array $rows): array
    {
        $checkedAt = now()->setTimezone($zone)->format('Y-m-d H:i:s');
        $latest = $this->source->latestWallTime($checkedAt);
        $threshold = max(1, (int) config('attendance.device_log.delay_threshold_minutes', 60));
        $lag = $latest === null ? null : (int) floor((Carbon::createFromFormat('Y-m-d H:i:s', $checkedAt, $zone)->getTimestamp() - Carbon::createFromFormat('Y-m-d H:i:s', $latest, $zone)->getTimestamp()) / 60);
        $companyLatest = collect($rows)->filter(fn (array $row): bool => $row['event_at'] !== null)->max('source_wall_time');

        return [
            'relay' => 'Legacy VLOG relay of UTime device punches, copied on its own schedule. Not real-time attendance.',
            'checked_at' => $checkedAt,
            'source_latest_wall_time' => $latest,
            'company_latest_wall_time_in_range' => $companyLatest,
            'lag_minutes' => $lag,
            'delay_threshold_minutes' => $threshold,
            'status' => $lag === null ? 'no_data' : ($lag > $threshold ? 'delayed' : 'recent'),
            // ATT-SYNC-02: the source was read, so connectivity is fine; relay delays are upstream.
            'connectivity' => 'ok',
        ] + $this->relayFreshness($zone, $checkedAt, $threshold);
    }

    /**
     * ATT-SYNC-02: biometric and GEO relays are reported apart. A biometric delay means the
     * upstream VLOG refresh has not run (outside NREE); a GEO delay up to the next scheduled
     * relay is expected. Neither is a connectivity failure.
     *
     * @return array<string, mixed>
     */
    public function relayFreshness(\DateTimeZone $zone, string $checkedAt, int $threshold): array
    {
        $latest = $this->source->latestWallTimeByRelay($checkedAt);
        if (! $latest['split']) {
            return ['relays_split' => false];
        }
        $now = Carbon::createFromFormat('Y-m-d H:i:s', $checkedAt, $zone);
        $minutes = fn (?string $wall): ?int => $wall === null ? null : (int) floor(($now->getTimestamp() - Carbon::createFromFormat('Y-m-d H:i:s', $wall, $zone)->getTimestamp()) / 60);
        $biometricLag = $minutes($latest['biometric']);
        [$lastRun, $nextRun] = self::geoSchedule($now);

        return [
            'relays_split' => true,
            'biometric' => [
                'latest_wall_time' => $latest['biometric'],
                'lag_minutes' => $biometricLag,
                'status' => $biometricLag === null ? 'no_data' : ($biometricLag > $threshold ? 'delayed' : 'recent'),
                'guidance' => 'Device punches arrive only when the legacy VLOG relay is refreshed upstream, outside NREE. A delay here is not an NREE import failure.',
            ],
            'geo' => [
                'latest_wall_time' => $latest['geo'],
                'last_scheduled_relay' => $lastRun,
                'next_scheduled_relay' => $nextRun,
                'status' => 'scheduled',
                'guidance' => 'GEO check-ins are relayed only at the scheduled times. Check-ins made after '.($lastRun ?? 'the last scheduled relay').' are expected to appear after '.($nextRun ?? 'the next scheduled relay').'.',
            ],
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string} last and next scheduled GEO relay (wall time)
     */
    private static function geoSchedule(Carbon $now): array
    {
        $times = collect(explode(',', (string) config('attendance.device_log.geo_relay_times', '')))
            ->map(fn (string $time): string => trim($time))
            ->filter(fn (string $time): bool => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1)
            ->sort()->values();
        if ($times->isEmpty()) {
            return [null, null];
        }
        $candidates = collect([-1, 0, 1])->flatMap(fn (int $day) => $times->map(fn (string $time) => $now->copy()->startOfDay()->addDays($day)->setTimeFromTimeString($time)));
        $last = $candidates->filter(fn (Carbon $run): bool => $run->lessThanOrEqualTo($now))->max();
        $next = $candidates->filter(fn (Carbon $run): bool => $run->greaterThan($now))->min();

        return [$last?->format('Y-m-d H:i'), $next?->format('Y-m-d H:i')];
    }

    private function instant(?string $wallTime, \DateTimeZone $zone): ?Carbon
    {
        if ($wallTime === null || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $wallTime) || str_starts_with($wallTime, '0000')) {
            return null;
        }
        $parsed = Carbon::createFromFormat('Y-m-d H:i:s', $wallTime, $zone);
        if ($parsed === null || $parsed->format('Y-m-d H:i:s') !== $wallTime) {
            return null;
        }

        return $parsed->utc();
    }

    private function covers(PunchIdentity $identity, Carbon $instant): bool
    {
        return ! $identity->effective_from->greaterThan($instant)
            && ($identity->effective_to === null || $identity->effective_to->greaterThan($instant));
    }

    private function sameTimeEventExists(string $companyId, string $code, Carbon $instant): bool
    {
        return PunchEvent::query()
            ->where('company_id', $companyId)
            ->where('event_at', $instant->copy()->utc())
            ->whereHas('identity', fn ($query) => $query->where('identity_value', $code))
            ->exists();
    }
}
