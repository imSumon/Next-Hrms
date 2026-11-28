<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B M4-B4C: company-scoped authority to approve initial employment
 * facts (HR decision artifacts) before an initial department import.
 *
 * Extends the action-grant CHECK constraint, keeping every existing key.
 * No row is read or written. Grants are still given only through the audited
 * hrms:authorize-attendance-payroll-action command.
 */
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
    'manage_attendance_setup',
    'manage_roster',
    'resolve_attendance_leave_conflict',
    'approve_initial_employment_facts'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('The approve_initial_employment_facts action key is retained. Rollback is not authorized.');
    }
};
