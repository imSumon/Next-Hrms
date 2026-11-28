<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-LEAVE-01 combined half days: two separately approved half-day requests
 * on one employee-date. The result version and the handoff line keep the
 * first-half request in leave_request_id and the second-half request in
 * second_half_leave_request_id; both leave types come from those requests.
 * The day uses the company's combined leave status code and counts exactly
 * two half-day units. Existing rows are unchanged: the new columns are null.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE attendance_policies
    ADD COLUMN combined_leave_status_code text NULL,
    ADD CONSTRAINT attendance_policies_combined_leave_status_chk CHECK (
        combined_leave_status_code IS NULL OR btrim(combined_leave_status_code) <> ''
    );

ALTER TABLE attendance_day_result_versions
    ADD COLUMN second_half_leave_request_id text NULL,
    DROP CONSTRAINT attendance_day_result_versions_leave_portion_chk;

ALTER TABLE attendance_day_result_versions
    ADD CONSTRAINT attendance_day_result_versions_leave_portion_chk CHECK (
        (leave_request_id IS NULL) = (leave_portion IS NULL)
        AND (leave_portion IS NULL OR leave_portion IN ('full', 'first_half', 'second_half', 'combined'))
        AND (leave_request_id IS NULL OR day_kind IS NULL OR day_kind = 'working')
        AND (COALESCE(leave_portion = 'combined', false) = (second_half_leave_request_id IS NOT NULL))
        AND (second_half_leave_request_id IS NULL OR second_half_leave_request_id <> leave_request_id)
    ),
    ADD CONSTRAINT attendance_day_result_versions_second_half_leave_fkey FOREIGN KEY (company_id, second_half_leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id);

ALTER TABLE attendance_payroll_handoff_lines
    ADD COLUMN second_half_leave_request_id text NULL,
    ADD CONSTRAINT attendance_payroll_handoff_lines_second_half_leave_chk CHECK (
        second_half_leave_request_id IS NULL
        OR (day_class = 'leave' AND leave_request_id IS NOT NULL AND second_half_leave_request_id <> leave_request_id)
    ),
    ADD CONSTRAINT attendance_payroll_handoff_lines_second_half_leave_fkey FOREIGN KEY (company_id, second_half_leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id);
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Combined half-day attendance schema is retained. Rollback is not authorized.');
    }
};
