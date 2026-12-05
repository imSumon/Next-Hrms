<?php

namespace App\Attendance;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only reader for the legacy shared device log (`all_att_log`). The table
 * has no company column and stores a time with no zone; it is never written.
 */
class DeviceLogSource
{
    public function isConfigured(): bool
    {
        $connection = config('attendance.device_log.connection');

        return is_string($connection) && $connection !== '' && is_array(config('database.connections.'.$connection));
    }

    /**
     * @return array{configured: bool, connection: ?string, table: string, source_name: string, driver: ?string}
     */
    public function describe(): array
    {
        $connection = config('attendance.device_log.connection');

        return [
            'configured' => $this->isConfigured(),
            'connection' => is_string($connection) && $connection !== '' ? $connection : null,
            'table' => (string) config('attendance.device_log.table'),
            'source_name' => (string) config('attendance.device_log.source_name'),
            'driver' => $this->isConfigured() ? (string) config('database.connections.'.$connection.'.driver') : null,
        ];
    }

    /**
     * Rows whose wall-clock time falls inside the inclusive range, oldest first.
     * Returns at most $limit rows plus a flag when more exist.
     *
     * @return array{rows: list<array{id: string, date: ?string, emp_code: ?string, area: ?string, balid: ?string, company: ?string, has_location: bool}>, truncated: bool}
     */
    public function read(string $fromWallTime, string $toWallTime, int $limit, ?array $cards = null): array
    {
        if (! $this->isConfigured()) {
            throw ValidationException::withMessages([
                'source' => 'The device log source is not configured.',
            ]);
        }
        // ATT-SYNC-01 rule 7: when a card list is given, only those cards are read. The shared
        // log has no company column and its area never decides ownership, so rows of cards that
        // are not registered to the company are never fetched or shown.
        if ($cards !== null && $cards === []) {
            return ['rows' => [], 'truncated' => false];
        }
        $connection = $this->readOnlyConnection();
        $rows = $connection->table((string) config('attendance.device_log.table'))
            ->select(['id', 'date', 'emp_code', 'area', 'balid', 'company'])
            // ATT-SYNC-03: only whether a GEO location exists is read, never the location itself.
            ->selectRaw("CASE WHEN location IS NOT NULL AND location <> '' THEN 1 ELSE 0 END AS has_location")
            ->where('date', '>=', $fromWallTime)
            ->where('date', '<=', $toWallTime)
            ->when($cards !== null, fn ($query) => $query->whereIn('emp_code', array_values($cards)))
            ->orderBy('date')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        return [
            'rows' => $rows->take($limit)->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'date' => $row->date === null ? null : (string) $row->date,
                'emp_code' => $row->emp_code === null ? null : (string) $row->emp_code,
                'area' => $row->area === null ? null : (string) $row->area,
                'balid' => $row->balid === null ? null : (string) $row->balid,
                'company' => $row->company === null ? null : (string) $row->company,
                'has_location' => (int) $row->has_location === 1,
            ])->values()->all(),
            'truncated' => $rows->count() > $limit,
        ];
    }

    /**
     * Latest valid source wall time not after $notAfterWallTime, from any card: how far the
     * legacy relay has delivered. Bounded by the date index; never a full scan.
     */
    public function latestWallTime(string $notAfterWallTime): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }
        $candidates = $this->readOnlyConnection()->table((string) config('attendance.device_log.table'))
            ->where('date', '<=', $notAfterWallTime)
            ->orderByDesc('date')
            ->limit(5)
            ->pluck('date');
        foreach ($candidates as $value) {
            $value = (string) $value;
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
            if ($parsed !== false && $parsed->format('Y-m-d H:i:s') === $value) {
                return $value;
            }
        }

        return null;
    }

    /**
     * ATT-SYNC-02: latest valid wall time per upstream relay. Biometric (UTime) rows carry no
     * company value; GEO rows carry the legacy company alias. `split` is false when the source
     * table has no company column, so the two relays cannot be told apart.
     *
     * @return array{biometric: ?string, geo: ?string, split: bool}
     */
    public function latestWallTimeByRelay(string $notAfterWallTime): array
    {
        if (! $this->isConfigured()) {
            return ['biometric' => null, 'geo' => null, 'split' => false];
        }
        try {
            $latest = fn (bool $geo): ?string => $this->firstValid($this->readOnlyConnection()->table((string) config('attendance.device_log.table'))
                ->where('date', '<=', $notAfterWallTime)
                ->when($geo, fn ($query) => $query->whereNotNull('company')->where('company', '<>', ''), fn ($query) => $query->where(fn ($inner) => $inner->whereNull('company')->orWhere('company', '')))
                ->orderByDesc('date')
                ->limit(5)
                ->pluck('date')
                ->all());

            return ['biometric' => $latest(false), 'geo' => $latest(true), 'split' => true];
        } catch (\Illuminate\Database\QueryException) {
            return ['biometric' => null, 'geo' => null, 'split' => false];
        }
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstValid(array $candidates): ?string
    {
        foreach ($candidates as $value) {
            $value = (string) $value;
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
            if ($parsed !== false && $parsed->format('Y-m-d H:i:s') === $value) {
                return $value;
            }
        }

        return null;
    }

    private function readOnlyConnection(): ConnectionInterface
    {
        $connection = DB::connection((string) config('attendance.device_log.connection'));
        match ($connection->getDriverName()) {
            'sqlite' => $connection->statement('PRAGMA query_only = ON'),
            'mysql', 'mariadb' => $connection->statement('SET SESSION TRANSACTION READ ONLY'),
            'pgsql' => $connection->statement('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'),
            default => throw ValidationException::withMessages([
                'source' => 'The device log source driver cannot be opened read only.',
            ]),
        };

        return $connection;
    }
}
