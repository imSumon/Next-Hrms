<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\PunchIdentity;
use App\Punch\DeviceEventIngestion;
use Illuminate\Support\Carbon;

/**
 * ATT-SYNC-02: NREE device-import history, kept in the existing audit storage
 * (one event per confirmed import run). There is no cursor that excludes rows:
 * every run imports by source date range and is idempotent, and the suggested
 * next range reaches back to anything that may still be missing — rows that
 * failed or were held, a truncated remainder, and the history of cards
 * registered after the last run.
 */
class DeviceSyncHistory
{
    public const SUBJECT = 'device_import';

    public const ACTION_COMPLETED = 'device_import_completed';

    public const ACTION_FAILED = 'device_import_failed';

    /** Outcomes that are counted as imported or as an idempotent duplicate; everything else is retried. */
    private const SETTLED = [DeviceEventIngestion::RECORDED, DeviceLogPreview::ALREADY_RECORDED];

    /**
     * Summary counts for display: imported, duplicate, skipped (card not attributable to this
     * company at that time) and failed (anything else that was not recorded).
     *
     * @param  array<string, int>  $counts
     * ATT-SYNC-03: blocked = source not authorized (unapproved time basis, unknown source, GEO
     * company mismatch); kept for a later run, not a failure.
     *
     * @return array{read: int, imported: int, duplicate: int, skipped: int, blocked: int, failed: int}
     */
    public static function summary(array $counts): array
    {
        $imported = (int) ($counts[DeviceEventIngestion::RECORDED] ?? 0);
        $duplicate = (int) ($counts[DeviceLogPreview::ALREADY_RECORDED] ?? 0);
        $skipped = (int) ($counts[DeviceLogPreview::UNMAPPED] ?? 0);
        $blocked = (int) array_sum(array_map(fn (string $key): int => (int) ($counts[$key] ?? 0), DeviceLogPreview::BLOCKED));
        $read = (int) array_sum($counts);

        return ['read' => $read, 'imported' => $imported, 'duplicate' => $duplicate, 'skipped' => $skipped, 'blocked' => $blocked, 'failed' => $read - $imported - $duplicate - $skipped - $blocked];
    }

    /**
     * @param  array<string, mixed>  $result  the confirmed DevicePunchBatchImport result
     */
    public function recordCompleted(string $companyId, array $result): AuditEvent
    {
        $retry = collect($result['rows'] ?? [])
            ->reject(fn (array $row): bool => in_array($row['outcome'] ?? null, self::SETTLED, true))
            ->map(fn (array $row): ?string => self::dateOf($row['source_wall_time'] ?? null))
            ->filter()
            ->min();
        if (($result['truncated'] ?? false) === true) {
            // Rows past the row limit were not read: the remainder starts at the last date read.
            $lastRead = collect($result['rows'] ?? [])->map(fn (array $row): ?string => self::dateOf($row['source_wall_time'] ?? null))->filter()->max();
            $retry = self::earliest($retry, $lastRead ?? (string) $result['from']);
        }
        // ATT-SYNC-03: a run narrowed to listed rows did not read the rest of its range.
        if (is_array($result['source_event_ids'] ?? null)) {
            $retry = self::earliest($retry, (string) $result['from']);
        }
        // A retry point from an earlier run that this run did not cover stays open.
        $previous = $this->lastCompleted($companyId);
        $carried = $previous['retry_from'] ?? null;
        if (is_string($carried) && $carried < (string) $result['from']) {
            $retry = self::earliest($retry, $carried);
        }

        return app(EmployeeAuditTrail::class)->record($companyId, self::SUBJECT, $companyId, self::ACTION_COMPLETED, null, [
            'status' => $result['status'] ?? null,
            'from' => $result['from'] ?? null,
            'to' => $result['to'] ?? null,
            'truncated' => (bool) ($result['truncated'] ?? false),
            'counts' => $result['counts'] ?? [],
            'summary' => self::summary($result['counts'] ?? []),
            'retry_from' => $retry,
            'time_bases' => $result['time_bases'] ?? null,
            'by_kind' => collect($result['rows'] ?? [])->groupBy(fn (array $row): string => (string) ($row['source_kind'] ?? 'unknown'))
                ->map(fn ($rows) => $rows->countBy(fn (array $row): string => (string) ($row['outcome'] ?? '')))->all(),
            'source_event_ids' => $result['source_event_ids'] ?? null,
            'fingerprint' => $result['fingerprint'] ?? null,
        ]);
    }

    public function recordFailed(string $companyId, string $from, string $to, string $reason): AuditEvent
    {
        return app(EmployeeAuditTrail::class)->record($companyId, self::SUBJECT, $companyId, self::ACTION_FAILED, null, [
            'status' => 'failed',
            'from' => $from,
            'to' => $to,
            'failure' => $reason,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastCompleted(string $companyId): ?array
    {
        return $this->latest($companyId, [self::ACTION_COMPLETED]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastAttempt(string $companyId): ?array
    {
        return $this->latest($companyId, [self::ACTION_COMPLETED, self::ACTION_FAILED]);
    }

    /**
     * The suggested next range. Null `from` means there is no history: the user chooses.
     * The range never exceeds the 31-day preview limit; a longer catch-up takes several runs.
     *
     * @return array{from: ?string, to: string, reasons: list<string>}
     */
    public function suggestedRange(string $companyId, string $today): array
    {
        $last = $this->lastCompleted($companyId);
        if ($last === null) {
            return ['from' => null, 'to' => $today, 'reasons' => ['No completed import yet. Choose the first range.']];
        }
        $reasons = ['Re-reads the last imported date; repeated rows are recognised and not stored twice.'];
        $from = (string) $last['to'];
        if (is_string($last['retry_from'] ?? null) && $last['retry_from'] < $from) {
            $from = $last['retry_from'];
            $reasons[] = 'Starts at '.$from.', the earliest date with rows that were not recorded last time (held, failed or not yet read).';
        }
        // Cards registered after the last run may have earlier history in the source.
        $newCard = PunchIdentity::query()
            ->where('company_id', $companyId)
            ->where('created_at', '>', Carbon::parse((string) $last['acted_at']))
            ->orderBy('effective_from')
            ->value('effective_from');
        if ($newCard !== null) {
            $cardFrom = Carbon::parse($newCard)->toDateString();
            if ($cardFrom < $from) {
                $from = $cardFrom;
                $reasons[] = 'Starts at '.$from.' because a card was registered after the last import with history from that date.';
            }
        }
        $from = min($from, $today);
        $to = min($today, Carbon::parse($from)->addDays(31)->toDateString());
        if ($to < $today) {
            $reasons[] = 'Limited to 31 days; run again for the rest up to '.$today.'.';
        }

        return ['from' => $from, 'to' => $to, 'reasons' => $reasons];
    }

    /**
     * @param  list<string>  $actions
     * @return array<string, mixed>|null
     */
    private function latest(string $companyId, array $actions): ?array
    {
        $event = AuditEvent::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', self::SUBJECT)
            ->where('subject_id', $companyId)
            ->whereIn('action_kind', $actions)
            ->orderByDesc('acted_at')
            ->orderByDesc('id')
            ->first();
        if (! $event instanceof AuditEvent) {
            return null;
        }
        $value = $event->new_value;
        $value = is_array($value) ? $value : (json_decode((string) $value, true) ?: []);

        return $value + ['action' => $event->action_kind, 'acted_at' => $event->acted_at?->toIso8601String(), 'acting_user_id' => $event->acting_user_id];
    }

    private static function dateOf(?string $wallTime): ?string
    {
        return is_string($wallTime) && preg_match('/^\d{4}-\d{2}-\d{2}/', $wallTime) === 1 ? substr($wallTime, 0, 10) : null;
    }

    private static function earliest(?string $a, ?string $b): ?string
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }
}
