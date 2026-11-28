<?php

namespace App\Attendance;

use Illuminate\Support\Facades\DB;

/**
 * Transaction-scoped advisory locks shared by attendance and leave paths.
 * Lock order: leave rows, then the employee lock, then attendance-period locks.
 */
class AttendanceLocks
{
    public static function employee(string $companyId, string $employeeId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', ['attendance-employee|'.$companyId.'|'.$employeeId]);
    }

    /**
     * Same key as AttendancePeriodRegistry::open(). Result writers take it shared,
     * so they never block each other; period finalization takes it exclusively,
     * so it waits for in-flight writers and later writers wait for it.
     */
    public static function periodKey(string $companyId): string
    {
        return 'attendance-period|'.$companyId;
    }

    public static function periodsShared(string $companyId): void
    {
        DB::select('SELECT pg_advisory_xact_lock_shared(hashtext(?)::bigint)', [self::periodKey($companyId)]);
    }

    public static function periodsExclusive(string $companyId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', [self::periodKey($companyId)]);
    }

    /**
     * Roster month lock state. Locking or reopening a month takes it
     * exclusively, before the roster_months row; employment-assignment writes
     * take it shared, after their row locks and before the period lock, so a
     * month cannot be locked between their check and their commit. Callers
     * that also need the period lock take this one first.
     */
    public static function rosterMonthKey(string $companyId): string
    {
        return 'roster-month|'.$companyId;
    }

    public static function rosterMonthsShared(string $companyId): void
    {
        DB::select('SELECT pg_advisory_xact_lock_shared(hashtext(?)::bigint)', [self::rosterMonthKey($companyId)]);
    }

    public static function rosterMonthsExclusive(string $companyId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', [self::rosterMonthKey($companyId)]);
    }
}
