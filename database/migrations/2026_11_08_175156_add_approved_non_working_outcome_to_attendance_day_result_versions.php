<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-CLASS-02: an approved correction on a holiday, weekly off or roster day
 * off records what its status meant under the company's codes at approval:
 * worked, not_worked, or unspecified when the status is not one of those
 * codes. Payroll reads this instead of today's codes. Existing rows, including
 * historical corrections, stay null.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE attendance_day_result_versions
    ADD COLUMN approved_non_working_outcome text NULL,
    ADD CONSTRAINT attendance_day_result_versions_non_working_outcome_chk CHECK (
        approved_non_working_outcome IS NULL
        OR (
            generation_kind = 'correction'
            AND day_kind IN ('weekly_off', 'holiday', 'roster_off')
            AND approved_non_working_outcome IN ('worked', 'not_worked', 'unspecified')
        )
    );
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Approved non-working outcome schema is retained. Rollback is not authorized.');
    }
};
