<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-FIX-01C (H9): the dedicated decide_attendance_correction action grant.
 *
 * Only the action-key CHECK changes: it keeps every existing key, in the same
 * order, and appends decide_attendance_correction. No grant row is read, written
 * or changed; grants are given only through the audited
 * hrms:authorize-attendance-payroll-action command.
 *
 * down() restores the previous CHECK, and refuses while any grant still uses the
 * new key (it never deletes a grant).
 */
return new class extends Migration
{
    private const EXISTING_KEYS = [
        'finalize_attendance_period',
        'reopen_attendance_period',
        'handoff_attendance_period',
        'review_missing_punch',
        'consume_attendance_handoff',
        'manage_attendance_setup',
        'manage_roster',
        'resolve_attendance_leave_conflict',
        'approve_initial_employment_facts',
        'review_punch_attribution',
        'manage_salary_structure',
        'manage_payroll_policy',
    ];

    public function up(): void
    {
        $this->replaceCheck([...self::EXISTING_KEYS, 'decide_attendance_correction']);
    }

    public function down(): void
    {
        $used = (int) DB::table('attendance_payroll_action_grants')->where('action_key', 'decide_attendance_correction')->count();
        if ($used > 0) {
            throw new RuntimeException('decide_attendance_correction grants exist. Revoke them through the audited command before rolling back; rollback never deletes a grant.');
        }
        $this->replaceCheck(self::EXISTING_KEYS);
    }

    /**
     * @param  list<string>  $keys
     */
    private function replaceCheck(array $keys): void
    {
        $list = implode(",\n    ", array_map(fn (string $key): string => "'".$key."'", $keys));
        DB::unprepared(<<<SQL
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

ALTER TABLE attendance_payroll_action_grants DROP CONSTRAINT attendance_payroll_action_grants_action_chk;
ALTER TABLE attendance_payroll_action_grants ADD CONSTRAINT attendance_payroll_action_grants_action_chk CHECK (action_key IN (
    {$list}
));
SQL);
    }
};
