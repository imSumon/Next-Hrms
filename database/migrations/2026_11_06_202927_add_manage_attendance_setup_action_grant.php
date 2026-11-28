<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE attendance_payroll_action_grants DROP CONSTRAINT attendance_payroll_action_grants_action_chk;
ALTER TABLE attendance_payroll_action_grants ADD CONSTRAINT attendance_payroll_action_grants_action_chk CHECK (action_key IN (
    'finalize_attendance_period',
    'reopen_attendance_period',
    'handoff_attendance_period',
    'review_missing_punch',
    'consume_attendance_handoff',
    'manage_attendance_setup'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Attendance action grants are retained. Rollback is not authorized.');
    }
};
