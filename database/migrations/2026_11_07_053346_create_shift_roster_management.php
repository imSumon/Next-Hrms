<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-ROSTER-01 Slice A and punch-window schema. Additive only: existing
 * undated default assignments keep working as a fallback, and legacy roster
 * rows (roster_state NULL) keep driving roster mode exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE company_memberships
    ADD COLUMN employee_id text NULL,
    ADD CONSTRAINT company_memberships_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id);

CREATE UNIQUE INDEX company_memberships_one_member_per_employee
    ON company_memberships (company_id, employee_id)
    WHERE employee_id IS NOT NULL;

ALTER TABLE employees
    ADD COLUMN department_id text NULL,
    ADD CONSTRAINT employees_department_fkey FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id);

ALTER TABLE shift_assignment_candidates
    ALTER COLUMN shift_id DROP NOT NULL,
    ADD COLUMN effective_from date NULL,
    ADD COLUMN effective_to date NULL,
    ADD COLUMN roster_entry_kind text NULL,
    ADD COLUMN roster_state text NULL,
    ADD COLUMN published_by_user_id text NULL,
    ADD COLUMN published_at timestamptz NULL,
    ADD CONSTRAINT shift_assignment_candidates_effective_kind_chk CHECK (
        candidate_kind = 'default' OR (effective_from IS NULL AND effective_to IS NULL)
    ),
    ADD CONSTRAINT shift_assignment_candidates_effective_range_chk CHECK (
        effective_to IS NULL OR (effective_from IS NOT NULL AND effective_to >= effective_from)
    ),
    ADD CONSTRAINT shift_assignment_candidates_entry_kind_chk CHECK (
        roster_entry_kind IS NULL OR (candidate_kind = 'roster' AND roster_entry_kind IN ('shift', 'off'))
    ),
    ADD CONSTRAINT shift_assignment_candidates_roster_state_chk CHECK (
        roster_state IS NULL OR (candidate_kind = 'roster' AND roster_state IN ('draft', 'published'))
    ),
    ADD CONSTRAINT shift_assignment_candidates_shift_presence_chk CHECK (
        (candidate_kind = 'default' AND shift_id IS NOT NULL)
        OR (candidate_kind = 'roster' AND (COALESCE(roster_entry_kind, 'shift') = 'shift') = (shift_id IS NOT NULL))
    ),
    ADD CONSTRAINT shift_assignment_candidates_published_chk CHECK (
        CASE WHEN roster_state = 'published'
            THEN published_at IS NOT NULL AND published_by_user_id IS NOT NULL
            ELSE published_at IS NULL AND published_by_user_id IS NULL
        END
    ),
    ADD CONSTRAINT shift_assignment_candidates_published_by_fkey FOREIGN KEY (published_by_user_id) REFERENCES users (id);

DROP INDEX shift_assignment_candidates_one_default;

CREATE UNIQUE INDEX shift_assignment_candidates_one_undated_default
    ON shift_assignment_candidates (company_id, employee_id)
    WHERE candidate_kind = 'default' AND effective_from IS NULL;

CREATE UNIQUE INDEX shift_assignment_candidates_dated_default_start
    ON shift_assignment_candidates (company_id, employee_id, effective_from)
    WHERE candidate_kind = 'default' AND effective_from IS NOT NULL;

CREATE TABLE roster_months (
    id text NOT NULL,
    company_id text NOT NULL,
    roster_month date NOT NULL,
    lock_state text NOT NULL,
    locked_by_user_id text NULL,
    locked_at timestamptz NULL,
    reopened_by_user_id text NULL,
    reopened_at timestamptz NULL,
    reopen_reason text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT roster_months_pkey PRIMARY KEY (id),
    CONSTRAINT roster_months_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT roster_months_first_day_chk CHECK (EXTRACT(DAY FROM roster_month) = 1),
    CONSTRAINT roster_months_state_chk CHECK (lock_state IN ('open', 'locked')),
    CONSTRAINT roster_months_locked_chk CHECK (lock_state <> 'locked' OR (locked_at IS NOT NULL AND locked_by_user_id IS NOT NULL)),
    CONSTRAINT roster_months_reopen_reason_chk CHECK (reopened_at IS NULL OR (reopened_by_user_id IS NOT NULL AND btrim(coalesce(reopen_reason, '')) <> '')),
    CONSTRAINT roster_months_company_month_unique UNIQUE (company_id, roster_month),
    CONSTRAINT roster_months_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT roster_months_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT roster_months_locked_by_fkey FOREIGN KEY (locked_by_user_id) REFERENCES users (id),
    CONSTRAINT roster_months_reopened_by_fkey FOREIGN KEY (reopened_by_user_id) REFERENCES users (id)
);

ALTER TABLE attendance_policies
    ADD COLUMN employee_future_roster_visible boolean NOT NULL DEFAULT false;

ALTER TABLE attendance_policies DROP CONSTRAINT attendance_policies_shift_winner_chk;
ALTER TABLE attendance_policies ADD CONSTRAINT attendance_policies_shift_winner_chk
    CHECK (shift_winner IN ('default', 'roster', 'hybrid'));

ALTER TABLE shift_versions
    ADD COLUMN punch_before_start_minutes integer NULL,
    ADD COLUMN punch_after_end_minutes integer NULL,
    ADD CONSTRAINT shift_versions_punch_before_chk CHECK (punch_before_start_minutes IS NULL OR punch_before_start_minutes BETWEEN 0 AND 720),
    ADD CONSTRAINT shift_versions_punch_after_chk CHECK (punch_after_end_minutes IS NULL OR punch_after_end_minutes BETWEEN 0 AND 720),
    ADD CONSTRAINT shift_versions_punch_window_chk CHECK (
        (punch_before_start_minutes IS NULL AND punch_after_end_minutes IS NULL)
        OR (
            COALESCE(punch_before_start_minutes, 0) + COALESCE(punch_after_end_minutes, 0)
            + (EXTRACT(EPOCH FROM (end_time - start_time)) / 60 + CASE WHEN crosses_midnight THEN 1440 ELSE 0 END)
        ) < 1440
    );

ALTER TABLE attendance_payroll_action_grants DROP CONSTRAINT attendance_payroll_action_grants_action_chk;
ALTER TABLE attendance_payroll_action_grants ADD CONSTRAINT attendance_payroll_action_grants_action_chk CHECK (action_key IN (
    'finalize_attendance_period',
    'reopen_attendance_period',
    'handoff_attendance_period',
    'review_missing_punch',
    'consume_attendance_handoff',
    'manage_attendance_setup',
    'manage_roster'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Shift and roster management schema is retained. Rollback is not authorized.');
    }
};
