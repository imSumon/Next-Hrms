<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PUNCH-CONF-002 (revised, PO 2026-12-05): configurable near-duplicate punch
 * suppression during attendance calculation only.
 *
 * - attendance_policies.duplicate_punch_seconds: 0 (default) disables it, so
 *   every existing company calculates exactly as before; at most 600 seconds.
 * - attendance_day_result_versions.ignored_duplicate_event_ids: the raw punch
 *   events a calculation treated as near-duplicates (JSON array of ids), as
 *   audit evidence. NULL when nothing was suppressed, so existing versions
 *   stay equal to their recalculation. Raw punch events are never changed.
 *
 * Additive only; no existing row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

ALTER TABLE attendance_policies
    ADD COLUMN duplicate_punch_seconds integer NOT NULL DEFAULT 0,
    ADD CONSTRAINT attendance_policies_duplicate_punch_seconds_chk CHECK (duplicate_punch_seconds BETWEEN 0 AND 600);

ALTER TABLE attendance_day_result_versions
    ADD COLUMN ignored_duplicate_event_ids jsonb NULL,
    ADD CONSTRAINT attendance_day_result_versions_ignored_duplicates_chk CHECK (
        ignored_duplicate_event_ids IS NULL
        OR (jsonb_typeof(ignored_duplicate_event_ids) = 'array' AND jsonb_array_length(ignored_duplicate_event_ids) > 0)
    );
SQL);
    }

    public function down(): void
    {
        if (DB::table('attendance_policies')->where('duplicate_punch_seconds', '>', 0)->exists()
            || DB::table('attendance_day_result_versions')->whereNotNull('ignored_duplicate_event_ids')->exists()) {
            throw new RuntimeException('Duplicate punch suppression is configured or recorded. Rollback never discards it.');
        }
        DB::unprepared(<<<'SQL'
ALTER TABLE attendance_day_result_versions
    DROP CONSTRAINT attendance_day_result_versions_ignored_duplicates_chk,
    DROP COLUMN ignored_duplicate_event_ids;
ALTER TABLE attendance_policies
    DROP CONSTRAINT attendance_policies_duplicate_punch_seconds_chk,
    DROP COLUMN duplicate_punch_seconds;
SQL);
    }
};
