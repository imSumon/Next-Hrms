<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-LEAVE-01: approved leave in attendance. Adds the per-leave-type status
 * mapping, the half-day split on new shift versions, leave references on
 * result versions, leave impact rows with correction-conflict resolution, a
 * finalization guard for unresolved impacts, leave and half-leave handoff
 * classes with integer half-day units, and the conflict-resolution grant.
 * Existing rows keep their values; every new column defaults to "no leave".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE attendance_leave_status_codes (
    company_id text NOT NULL,
    leave_type_id text NOT NULL,
    full_day_status_code text NOT NULL,
    half_day_status_code text NULL,
    updated_by_user_id text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_leave_status_codes_pkey PRIMARY KEY (company_id, leave_type_id),
    CONSTRAINT attendance_leave_status_codes_codes_chk CHECK (
        btrim(full_day_status_code) <> ''
        AND (half_day_status_code IS NULL OR btrim(half_day_status_code) <> '')
    ),
    CONSTRAINT attendance_leave_status_codes_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT attendance_leave_status_codes_leave_type_fkey FOREIGN KEY (company_id, leave_type_id) REFERENCES leave_types (company_id, id),
    CONSTRAINT attendance_leave_status_codes_updated_by_fkey FOREIGN KEY (updated_by_user_id) REFERENCES users (id)
);

ALTER TABLE shift_versions
    ADD COLUMN half_split_minutes integer NULL,
    ADD CONSTRAINT shift_versions_half_split_chk CHECK (
        half_split_minutes IS NULL
        OR (
            half_split_minutes > 0
            AND half_split_minutes < (EXTRACT(EPOCH FROM (end_time - start_time)) / 60 + CASE WHEN crosses_midnight THEN 1440 ELSE 0 END)
        )
    );

CREATE FUNCTION guard_shift_version_half_split() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.half_split_minutes IS DISTINCT FROM OLD.half_split_minutes THEN
        RAISE EXCEPTION 'The half-day split is set when a shift version is added. Add a new shift version to change it.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER shift_versions_half_split_guard
    BEFORE UPDATE ON shift_versions
    FOR EACH ROW
    EXECUTE FUNCTION guard_shift_version_half_split();

ALTER TABLE attendance_day_result_versions
    ADD COLUMN leave_request_id text NULL,
    ADD COLUMN leave_portion text NULL,
    ADD CONSTRAINT attendance_day_result_versions_leave_portion_chk CHECK (
        (leave_request_id IS NULL) = (leave_portion IS NULL)
        AND (leave_portion IS NULL OR leave_portion IN ('full', 'first_half', 'second_half'))
        AND (leave_request_id IS NULL OR day_kind IS NULL OR day_kind = 'working')
    ),
    ADD CONSTRAINT attendance_day_result_versions_leave_request_fkey FOREIGN KEY (company_id, leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id),
    DROP CONSTRAINT attendance_day_result_versions_generation_chk;

ALTER TABLE attendance_day_result_versions
    ADD CONSTRAINT attendance_day_result_versions_generation_chk
        CHECK (generation_kind IN ('calculated', 'correction', 'missing_punch', 'correction_superseded'));

CREATE TABLE attendance_leave_impacts (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    work_date date NOT NULL,
    leave_request_id text NOT NULL,
    source text NOT NULL,
    leave_cancellation_request_id text NULL,
    state text NOT NULL,
    flagged_version_id text NOT NULL,
    resolution_kind text NULL,
    resolved_version_id text NULL,
    resolved_by_user_id text NULL,
    resolved_at timestamptz NULL,
    resolution_reason text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_leave_impacts_pkey PRIMARY KEY (id),
    CONSTRAINT attendance_leave_impacts_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT attendance_leave_impacts_source_chk CHECK (
        source IN ('leave_approved', 'leave_cancelled')
        AND (source = 'leave_cancelled') = (leave_cancellation_request_id IS NOT NULL)
    ),
    CONSTRAINT attendance_leave_impacts_state_chk CHECK (state IN ('pending', 'resolved', 'correction_kept', 'superseded')),
    CONSTRAINT attendance_leave_impacts_resolution_chk CHECK (
        CASE state
            WHEN 'pending' THEN resolution_kind IS NULL AND resolved_version_id IS NULL AND resolved_by_user_id IS NULL AND resolved_at IS NULL AND resolution_reason IS NULL
            WHEN 'resolved' THEN resolution_kind IN ('recalculated', 'correction_superseded') AND resolved_version_id IS NOT NULL AND resolved_at IS NOT NULL
                AND (resolution_kind <> 'correction_superseded' OR (resolved_by_user_id IS NOT NULL AND resolution_reason IS NOT NULL AND btrim(resolution_reason) <> ''))
            WHEN 'correction_kept' THEN resolution_kind = 'correction_kept' AND resolved_version_id IS NOT NULL AND resolved_at IS NOT NULL
                AND resolved_by_user_id IS NOT NULL AND resolution_reason IS NOT NULL AND btrim(resolution_reason) <> ''
            ELSE resolution_kind = 'superseded_by_cancellation' AND resolved_at IS NOT NULL AND resolved_version_id IS NULL
        END
    ),
    CONSTRAINT attendance_leave_impacts_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT attendance_leave_impacts_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT attendance_leave_impacts_request_fkey FOREIGN KEY (company_id, leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id),
    CONSTRAINT attendance_leave_impacts_cancellation_fkey FOREIGN KEY (company_id, leave_cancellation_request_id)
        REFERENCES leave_cancellation_requests (company_id, id),
    CONSTRAINT attendance_leave_impacts_flagged_version_fkey FOREIGN KEY (company_id, flagged_version_id)
        REFERENCES attendance_day_result_versions (company_id, id),
    CONSTRAINT attendance_leave_impacts_resolved_version_fkey FOREIGN KEY (company_id, resolved_version_id)
        REFERENCES attendance_day_result_versions (company_id, id),
    CONSTRAINT attendance_leave_impacts_resolved_by_fkey FOREIGN KEY (resolved_by_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX attendance_leave_impacts_one_pending
    ON attendance_leave_impacts (company_id, employee_id, work_date, leave_request_id, source)
    WHERE state = 'pending';

CREATE INDEX attendance_leave_impacts_pending_dates_idx
    ON attendance_leave_impacts (company_id, work_date)
    WHERE state = 'pending';

CREATE FUNCTION guard_attendance_leave_impact() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Leave impact rows are kept as history and cannot be deleted.' USING ERRCODE = '23514';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'pending' THEN
            RAISE EXCEPTION 'A leave impact starts pending.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.state <> 'pending' THEN
        RAISE EXCEPTION 'A resolved leave impact cannot be changed.' USING ERRCODE = '23514';
    END IF;
    IF ROW(NEW.id, NEW.company_id, NEW.employee_id, NEW.work_date, NEW.leave_request_id, NEW.source,
           NEW.leave_cancellation_request_id, NEW.flagged_version_id, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.company_id, OLD.employee_id, OLD.work_date, OLD.leave_request_id, OLD.source,
           OLD.leave_cancellation_request_id, OLD.flagged_version_id, OLD.created_at) THEN
        RAISE EXCEPTION 'A leave impact keeps its flagged details.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'pending' THEN
        RAISE EXCEPTION 'A pending leave impact changes only by resolution.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state IN ('correction_kept') OR NEW.resolution_kind = 'correction_superseded' THEN
        IF NOT EXISTS (
            SELECT 1 FROM attendance_payroll_action_grants
            WHERE company_id = NEW.company_id AND user_id = NEW.resolved_by_user_id AND action_key = 'resolve_attendance_leave_conflict'
        ) THEN
            RAISE EXCEPTION 'Resolving a leave and correction conflict needs the resolve_attendance_leave_conflict grant.' USING ERRCODE = '42501';
        END IF;
    END IF;
    IF NEW.resolved_version_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM attendance_day_result_versions
        WHERE company_id = NEW.company_id AND id = NEW.resolved_version_id
          AND employee_id = NEW.employee_id AND work_date = NEW.work_date
    ) THEN
        RAISE EXCEPTION 'A leave impact resolves only with a result version of the same employee and date.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_leave_impacts_guard
    BEFORE INSERT OR UPDATE OR DELETE ON attendance_leave_impacts
    FOR EACH ROW
    EXECUTE FUNCTION guard_attendance_leave_impact();

CREATE FUNCTION guard_attendance_period_leave_impacts() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.period_state = 'finalized' AND OLD.period_state IS DISTINCT FROM 'finalized' AND EXISTS (
        SELECT 1 FROM attendance_leave_impacts
        WHERE company_id = NEW.company_id AND state = 'pending'
          AND work_date BETWEEN NEW.period_start AND NEW.period_end
    ) THEN
        RAISE EXCEPTION 'Unresolved leave impacts in this period must be recalculated or resolved before finalization.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_periods_leave_impact_guard
    BEFORE UPDATE ON attendance_periods
    FOR EACH ROW
    EXECUTE FUNCTION guard_attendance_period_leave_impacts();

ALTER TABLE attendance_payroll_handoffs
    ADD COLUMN leave_count integer NOT NULL DEFAULT 0,
    ADD COLUMN half_leave_count integer NOT NULL DEFAULT 0,
    ADD COLUMN leave_half_units_total integer NOT NULL DEFAULT 0,
    DROP CONSTRAINT attendance_payroll_handoffs_counts_chk,
    DROP CONSTRAINT attendance_payroll_handoffs_reconciled_chk;

ALTER TABLE attendance_payroll_handoffs
    ADD CONSTRAINT attendance_payroll_handoffs_counts_chk CHECK (
        employee_count >= 0 AND line_count >= 0 AND present_count >= 0 AND incomplete_count >= 0
        AND non_working_count >= 0 AND other_status_count >= 0 AND late_seconds_total >= 0
        AND leave_count >= 0 AND half_leave_count >= 0 AND leave_half_units_total >= 0
    ),
    ADD CONSTRAINT attendance_payroll_handoffs_reconciled_chk CHECK (
        line_count = present_count + incomplete_count + non_working_count + other_status_count + leave_count + half_leave_count
        AND leave_half_units_total = 2 * leave_count + half_leave_count
    );

ALTER TABLE attendance_payroll_handoff_lines
    ADD COLUMN leave_half_units smallint NOT NULL DEFAULT 0,
    ADD COLUMN leave_request_id text NULL,
    DROP CONSTRAINT attendance_payroll_handoff_lines_class_chk;

ALTER TABLE attendance_payroll_handoff_lines
    ADD CONSTRAINT attendance_payroll_handoff_lines_class_chk CHECK (
        day_class IN ('present', 'incomplete', 'non_working', 'other', 'leave', 'half_leave')
    ),
    ADD CONSTRAINT attendance_payroll_handoff_lines_leave_units_chk CHECK (
        leave_half_units = (CASE day_class WHEN 'leave' THEN 2 WHEN 'half_leave' THEN 1 ELSE 0 END)
        AND (day_class IN ('leave', 'half_leave')) = (leave_request_id IS NOT NULL)
    ),
    ADD CONSTRAINT attendance_payroll_handoff_lines_leave_request_fkey FOREIGN KEY (company_id, leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id);

ALTER TABLE attendance_payroll_action_grants DROP CONSTRAINT attendance_payroll_action_grants_action_chk;
ALTER TABLE attendance_payroll_action_grants ADD CONSTRAINT attendance_payroll_action_grants_action_chk CHECK (action_key IN (
    'finalize_attendance_period',
    'reopen_attendance_period',
    'handoff_attendance_period',
    'review_missing_punch',
    'consume_attendance_handoff',
    'manage_attendance_setup',
    'manage_roster',
    'resolve_attendance_leave_conflict'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Approved-leave attendance schema is retained. Rollback is not authorized.');
    }
};
