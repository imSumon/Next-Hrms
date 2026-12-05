<?php

namespace App\Punch;

use App\Attendance\DeviceLogPreview;
use App\Attendance\DeviceSourceAuthorization;
use Illuminate\Validation\ValidationException;

/**
 * Company-scoped device-log batch: preview, classify, and import only through
 * DeviceEventIngestion. Source wall times are passed unchanged. Conversion to
 * an offset-aware instant is Decision A and is not applied here. Exception
 * rows stay in the response; no exception table is written.
 */
class DevicePunchBatchImport
{
    /**
     * @var list<string>
     */
    public const BLOCKING_DECISIONS = [
        'Decision A: all_att_log.date stores no timezone. The batch passes that value unchanged and does not treat it as Asia/Dhaka or UTC. DeviceEventIngestion accepts only an explicit UTC offset, so naive source times cannot be recorded until the source clock is approved.',
        'Durable batch and exception tables are not approved. This response is the reconciliation record. Nothing is discarded.',
        'Authorize a live, read-only connection to the legacy master database. Only a 2026-10-02 dump and local synthetic fixtures have been inspected.',
        'Name who registers card numbers under Card identities for each company, and whether device import uses a dedicated grant. Today the existing punch-recording writer grant is required.',
    ];

    public function __construct(private DeviceLogPreview $preview, private DeviceEventIngestion $ingestion, private DeviceSourceAuthorization $authorization) {}

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  list<string>|null  $sourceEventIds  ATT-SYNC-03: optional narrowing for controlled runs
     */
    public function run(string $companyId, string $from, string $to, bool $confirm, ?string $fingerprint, ?array $sourceEventIds = null): array
    {
        $sourceEventIds = $sourceEventIds === null ? null : self::normaliseIds($sourceEventIds);
        $preview = $this->preview->build($companyId, $from, $to, $sourceEventIds);
        $preview['source_event_ids'] = $sourceEventIds;
        $expected = $this->fingerprint($preview);
        $report = [
            'source' => $preview['source'],
            'from' => $preview['from'],
            'to' => $preview['to'],
            'time_basis' => $this->timeBasis(),
            'time_bases' => $this->authorization->bases(),
            'source_event_ids' => $sourceEventIds,
            'row_count' => $preview['row_count'],
            'truncated' => $preview['truncated'],
            'max_rows' => $preview['max_rows'],
            'counts' => $preview['counts'],
            'rows' => $preview['rows'],
            'fingerprint' => $expected,
            'import_confirmed' => false,
            'writes_enabled' => false,
            'durable_exception_storage' => false,
            'status' => 'not_confirmed',
            'blocking_decisions' => self::BLOCKING_DECISIONS,
        ];
        if (! $confirm) {
            return $report;
        }
        if (! is_string($fingerprint) || ! hash_equals($expected, $fingerprint)) {
            throw ValidationException::withMessages([
                'fingerprint' => 'The source rows or card mappings changed after the preview. Preview again and confirm the new fingerprint.',
            ]);
        }

        $rows = [];
        $counts = array_fill_keys([
            DeviceEventIngestion::RECORDED,
            DeviceLogPreview::ALREADY_RECORDED,
            DeviceEventIngestion::SOURCE_EVENT_CONFLICT,
            DeviceLogPreview::UNMAPPED,
            DeviceLogPreview::AMBIGUOUS,
            DeviceLogPreview::INVALID_TIMESTAMP,
            DeviceLogPreview::INVALID_IDENTITY,
            DeviceLogPreview::INVALID_SOURCE_EVENT,
            DeviceLogPreview::TIME_BASIS_UNAPPROVED,
            DeviceLogPreview::UNKNOWN_SOURCE,
            DeviceLogPreview::GEO_COMPANY_MISMATCH,
        ], 0);
        foreach ($preview['rows'] as $row) {
            $line = $this->processRow($row);
            $counts[$line['outcome']]++;
            $rows[] = $line;
        }

        // PUNCH-CONF-002 (revised): an identical repeat is idempotent, not an exception.
        $recorded = $counts[DeviceEventIngestion::RECORDED] + $counts[DeviceLogPreview::ALREADY_RECORDED];
        $held = $preview['row_count'] - $recorded;

        return [
            'source' => $preview['source'],
            'from' => $preview['from'],
            'to' => $preview['to'],
            'time_basis' => $report['time_basis'],
            'time_bases' => $report['time_bases'],
            'source_event_ids' => $sourceEventIds,
            'row_count' => count($rows),
            'truncated' => $preview['truncated'],
            'max_rows' => $preview['max_rows'],
            'counts' => $counts,
            'rows' => $rows,
            'fingerprint' => $expected,
            'import_confirmed' => true,
            'writes_enabled' => false,
            'durable_exception_storage' => false,
            'status' => $held > 0 ? 'completed_with_exceptions' : 'completed',
            'blocking_decisions' => self::BLOCKING_DECISIONS,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    public function fingerprint(array $preview): string
    {
        $payload = [
            'from' => $preview['from'] ?? null,
            'to' => $preview['to'] ?? null,
            'rows' => collect($preview['rows'] ?? [])->map(fn (array $row): array => [
                'source_event_id' => $row['source_event_id'] ?? null,
                'source_wall_time' => $row['source_wall_time'] ?? null,
                'identity_value' => $row['identity_value'] ?? null,
                'employee_id' => $row['employee_id'] ?? null,
                'outcome' => $row['outcome'] ?? null,
                // ATT-SYNC-03: the classification and the basis applied are part of what is confirmed.
                'source_kind' => $row['source_kind'] ?? null,
                'source_company_alias' => $row['source_company_alias'] ?? null,
                'time_basis' => $row['time_basis'] ?? null,
            ])->values()->all(),
            'time_bases' => $this->authorization->bases(),
            'source_event_ids' => $preview['source_event_ids'] ?? null,
        ];

        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function normaliseIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map(fn ($id): string => trim((string) $id), $ids)));
        sort($ids, SORT_STRING);

        return $ids;
    }

    private function timeBasis(): string
    {
        $bases = $this->authorization->bases();
        $describe = fn (?string $zone): string => $zone === null ? 'not approved (blocked)' : "read as local wall time in {$zone}, unchanged";

        return 'GEO: '.$describe($bases[DeviceSourceAuthorization::GEO]).'. Biometric: '.$describe($bases[DeviceSourceAuthorization::BIOMETRIC]).'. Unknown sources: never imported. Server receipt time is not substituted.';
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function processRow(array $row): array
    {
        if (($row['outcome'] ?? null) !== DeviceLogPreview::IMPORTABLE) {
            return $row + ['event_id' => $row['event_id'] ?? null];
        }

        $wallTime = isset($row['source_wall_time']) ? (string) $row['source_wall_time'] : null;
        // ATT-SYNC-03: an importable row always carries its kind's approved basis (the preview
        // blocks the rest); the check is repeated so nothing naive or unapproved is ingested.
        $timezone = isset($row['time_basis']) && is_string($row['time_basis']) ? $row['time_basis'] : null;
        if ($timezone === null || $timezone !== $this->authorization->basis((string) ($row['source_kind'] ?? ''))) {
            return array_merge($row, [
                'outcome' => DeviceLogPreview::TIME_BASIS_UNAPPROVED,
                'message' => 'The time basis for this source is not approved.',
                'event_id' => null,
                'event_at' => null,
            ]);
        }
        $eventAt = $wallTime;
        if ($timezone !== null) {
            $eventAt = SourceWallTime::toInstant($wallTime, $timezone);
            if ($eventAt === null) {
                return array_merge($row, [
                    'outcome' => DeviceLogPreview::INVALID_TIMESTAMP,
                    'message' => "The source time is not an exact local time in {$timezone}.",
                    'event_id' => null,
                    'event_at' => null,
                ]);
            }
        }

        $ingested = $this->ingestion->ingest(
            isset($row['source_event_id']) ? (string) $row['source_event_id'] : null,
            isset($row['identity_value']) ? (string) $row['identity_value'] : null,
            $eventAt,
        );

        return array_merge($row, [
            'event_at' => $timezone !== null ? $eventAt : null,
            'outcome' => $ingested['outcome'],
            'message' => $ingested['message'],
            'event_id' => $ingested['event_id'],
            'punch_identity_id' => $ingested['punch_identity_id'],
            'employee_id' => $ingested['employee_id'] ?? $row['employee_id'] ?? null,
        ]);
    }
}
