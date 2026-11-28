<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-CALC-UAT-09 (Gate 6B-1, P1-P3): audited punch attribution.
 *
 * A real electronic punch that lies inside the punch windows of two attendance
 * dates refuses both dates. An attribution records which one date the punch
 * belongs to, with a reason and evidence, decided by an independent reviewer
 * holding the new review_punch_attribution grant. Approved attributions are
 * honoured by the attendance processor; punch events themselves are never
 * changed.
 *
 * - At most one submitted or approved attribution per punch event (an approved
 *   one is never silently replaced; rejected ones stay as history).
 * - Decisions are final: only submitted -> approved/rejected is allowed, with
 *   the decider and time; nothing else is ever updated and nothing is deleted.
 * - The candidate dates are the two dates computed by the server when the
 *   request was submitted; the selected date must be one of them.
 *
 * Extends the action-grant CHECK constraint with review_punch_attribution,
 * keeping every existing key. No grant row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

CREATE TABLE attendance_punch_attributions (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    punch_event_id text NOT NULL,
    earlier_work_date date NOT NULL,
    later_work_date date NOT NULL,
    selected_work_date date NOT NULL,
    state text NOT NULL,
    reason text NOT NULL,
    evidence text NOT NULL,
    requested_by_user_id text NOT NULL,
    requested_at timestamptz NOT NULL,
    decided_by_user_id text NULL,
    decided_at timestamptz NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_punch_attributions_pkey PRIMARY KEY (id),
    CONSTRAINT attendance_punch_attributions_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT attendance_punch_attributions_dates_chk CHECK (earlier_work_date < later_work_date),
    CONSTRAINT attendance_punch_attributions_selected_chk CHECK (selected_work_date IN (earlier_work_date, later_work_date)),
    CONSTRAINT attendance_punch_attributions_state_chk CHECK (state IN ('submitted', 'approved', 'rejected')),
    CONSTRAINT attendance_punch_attributions_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT attendance_punch_attributions_evidence_chk CHECK (btrim(evidence) <> ''),
    CONSTRAINT attendance_punch_attributions_decided_chk CHECK ((state = 'submitted') = (decided_at IS NULL) AND (decided_at IS NULL) = (decided_by_user_id IS NULL)),
    CONSTRAINT attendance_punch_attributions_independent_chk CHECK (decided_by_user_id IS NULL OR decided_by_user_id <> requested_by_user_id),
    CONSTRAINT attendance_punch_attributions_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT attendance_punch_attributions_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT attendance_punch_attributions_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT attendance_punch_attributions_punch_fkey FOREIGN KEY (company_id, punch_event_id) REFERENCES punch_events (company_id, id),
    CONSTRAINT attendance_punch_attributions_requested_by_fkey FOREIGN KEY (requested_by_user_id) REFERENCES users (id),
    CONSTRAINT attendance_punch_attributions_decided_by_fkey FOREIGN KEY (decided_by_user_id) REFERENCES users (id)
);

-- One open or approved attribution per punch; rejected requests stay as history.
CREATE UNIQUE INDEX attendance_punch_attributions_one_active
    ON attendance_punch_attributions (company_id, punch_event_id)
    WHERE state IN ('submitted', 'approved');

CREATE INDEX attendance_punch_attributions_employee_state
    ON attendance_punch_attributions (company_id, employee_id, state);

CREATE FUNCTION guard_attendance_punch_attribution() RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Punch attributions are retained.';
    END IF;
    IF OLD.state <> 'submitted'
        OR NEW.state NOT IN ('approved', 'rejected')
        OR NEW.id IS DISTINCT FROM OLD.id
        OR NEW.company_id IS DISTINCT FROM OLD.company_id
        OR NEW.employee_id IS DISTINCT FROM OLD.employee_id
        OR NEW.punch_event_id IS DISTINCT FROM OLD.punch_event_id
        OR NEW.earlier_work_date IS DISTINCT FROM OLD.earlier_work_date
        OR NEW.later_work_date IS DISTINCT FROM OLD.later_work_date
        OR NEW.selected_work_date IS DISTINCT FROM OLD.selected_work_date
        OR NEW.reason IS DISTINCT FROM OLD.reason
        OR NEW.evidence IS DISTINCT FROM OLD.evidence
        OR NEW.requested_by_user_id IS DISTINCT FROM OLD.requested_by_user_id
        OR NEW.requested_at IS DISTINCT FROM OLD.requested_at
        OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'A punch attribution can only be decided once; decided attributions are final.';
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_punch_attributions_guard
    BEFORE UPDATE OR DELETE ON attendance_punch_attributions
    FOR EACH ROW
    EXECUTE FUNCTION guard_attendance_punch_attribution();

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
    'approve_initial_employment_facts',
    'review_punch_attribution'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Punch attributions are retained evidence. Rollback is not authorized; use a reviewed forward migration.');
    }
};
