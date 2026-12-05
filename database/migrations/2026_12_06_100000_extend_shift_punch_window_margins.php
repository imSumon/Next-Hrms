<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GAP-P1-PW-01 (D-P1-A, PO 2026-12-05): each shift-specific punch margin may be
 * 0–1439 minutes instead of 0–720, so verified legacy windows such as 07:30 →
 * 05:55 next morning are stored without truncation.
 *
 * Only the two per-margin CHECKs change. shift_versions_punch_window_chk (before +
 * shift duration + after < 1440) is untouched and stays the governing limit, so
 * a window is still shorter than 24 hours and never reaches the same shift's
 * window on the next date. No row is read, written or changed.
 *
 * down() restores 0–720 and refuses while any version uses a margin above 720
 * (it never changes a shift version).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceChecks(1439);
    }

    public function down(): void
    {
        $wide = (int) DB::table('shift_versions')
            ->where('punch_before_start_minutes', '>', 720)
            ->orWhere('punch_after_end_minutes', '>', 720)
            ->count();
        if ($wide > 0) {
            throw new RuntimeException('Shift versions with a punch margin above 720 minutes exist. Replace them through the audited shift setup before rolling back; rollback never changes a shift version.');
        }
        $this->replaceChecks(720);
    }

    private function replaceChecks(int $max): void
    {
        DB::unprepared(<<<SQL
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

ALTER TABLE shift_versions DROP CONSTRAINT shift_versions_punch_before_chk;
ALTER TABLE shift_versions DROP CONSTRAINT shift_versions_punch_after_chk;
ALTER TABLE shift_versions ADD CONSTRAINT shift_versions_punch_before_chk CHECK (punch_before_start_minutes IS NULL OR punch_before_start_minutes BETWEEN 0 AND {$max});
ALTER TABLE shift_versions ADD CONSTRAINT shift_versions_punch_after_chk CHECK (punch_after_end_minutes IS NULL OR punch_after_end_minutes BETWEEN 0 AND {$max});
SQL);
    }
};
