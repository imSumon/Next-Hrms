<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LEAVE-CORE-04: cancellation of approved leave. A cancellation request is
 * reviewed by a separately granted reviewer. Only an approved cancellation
 * turns the leave request to cancelled, releases its day slots and reverses
 * the original deduction exactly once through an append-only credit. The
 * original approval, deduction and day rows stay as history. Approval of leave
 * and of cancellation is serialized against attendance-period opening and
 * finalization.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leave_cancellation_reviewers (
    company_id text NOT NULL,
    user_id text NOT NULL,
    authorized_at timestamptz NOT NULL,
    CONSTRAINT leave_cancellation_reviewers_pkey PRIMARY KEY (company_id, user_id),
    CONSTRAINT leave_cancellation_reviewers_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_cancellation_reviewers_user_id_fkey FOREIGN KEY (user_id) REFERENCES users (id)
);

CREATE TABLE leave_cancellation_requests (
    id text NOT NULL,
    company_id text NOT NULL,
    leave_request_id text NOT NULL,
    employee_id text NOT NULL,
    state text NOT NULL,
    request_channel text NOT NULL,
    reason text NOT NULL,
    requested_by_user_id text NOT NULL,
    requested_at timestamptz NOT NULL,
    closed_by_user_id text NULL,
    closed_at timestamptz NULL,
    close_note text NULL,
    attendance_impact jsonb NULL,
    attendance_impact_state text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT leave_cancellation_requests_pkey PRIMARY KEY (id),
    CONSTRAINT leave_cancellation_requests_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT leave_cancellation_requests_state_chk CHECK (state IN ('pending', 'approved', 'rejected', 'withdrawn')),
    CONSTRAINT leave_cancellation_requests_channel_chk CHECK (request_channel IN ('self', 'assisted')),
    CONSTRAINT leave_cancellation_requests_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT leave_cancellation_requests_closed_chk CHECK (
        (state = 'pending') = (closed_at IS NULL)
        AND (closed_at IS NULL) = (closed_by_user_id IS NULL)
        AND (state = 'pending' OR (close_note IS NOT NULL AND btrim(close_note) <> ''))
    ),
    CONSTRAINT leave_cancellation_requests_impact_chk CHECK (
        (state = 'approved') = (attendance_impact IS NOT NULL)
        AND (attendance_impact IS NULL) = (attendance_impact_state IS NULL)
        AND (attendance_impact IS NULL OR jsonb_typeof(attendance_impact) = 'array')
        AND (attendance_impact_state IS NULL OR attendance_impact_state IN ('none', 'pending_review'))
    ),
    CONSTRAINT leave_cancellation_requests_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT leave_cancellation_requests_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_cancellation_requests_request_fkey FOREIGN KEY (company_id, leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id),
    CONSTRAINT leave_cancellation_requests_requested_by_fkey FOREIGN KEY (requested_by_user_id) REFERENCES users (id),
    CONSTRAINT leave_cancellation_requests_closed_by_fkey FOREIGN KEY (closed_by_user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX leave_cancellation_requests_one_pending
    ON leave_cancellation_requests (company_id, leave_request_id)
    WHERE state = 'pending';

CREATE UNIQUE INDEX leave_cancellation_requests_one_approved
    ON leave_cancellation_requests (company_id, leave_request_id)
    WHERE state = 'approved';

CREATE INDEX leave_cancellation_requests_queue_idx
    ON leave_cancellation_requests (company_id, requested_at)
    WHERE state = 'pending';

ALTER TABLE leave_requests
    DROP CONSTRAINT leave_requests_state_chk,
    DROP CONSTRAINT leave_requests_levels_chk;

ALTER TABLE leave_requests
    ADD CONSTRAINT leave_requests_state_chk CHECK (state IN ('pending', 'approved', 'rejected', 'withdrawn', 'cancelled')),
    ADD CONSTRAINT leave_requests_levels_chk CHECK (
        required_levels IN (1, 2)
        AND approved_levels BETWEEN 0 AND required_levels
        AND (state NOT IN ('approved', 'cancelled') OR approved_levels = required_levels)
        AND (state IN ('approved', 'cancelled') OR approved_levels < required_levels)
    );

CREATE FUNCTION assert_attendance_dates_open(p_company_id text, p_from date, p_to date, p_message text) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('attendance-period|' || p_company_id)::bigint);
    PERFORM 1 FROM attendance_periods
    WHERE company_id = p_company_id AND period_start <= p_to AND period_end >= p_from
    FOR SHARE;
    IF EXISTS (
        SELECT 1 FROM attendance_periods
        WHERE company_id = p_company_id AND period_state = 'finalized'
          AND period_start <= p_to AND period_end >= p_from
    ) THEN
        RAISE EXCEPTION '%', p_message USING ERRCODE = '23514';
    END IF;
END;
$$;

CREATE FUNCTION approved_cancellation_exists(p_company_id text, p_leave_request_id text) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT EXISTS (
        SELECT 1 FROM leave_cancellation_requests
        WHERE company_id = p_company_id AND leave_request_id = p_leave_request_id AND state = 'approved'
    )
$$;

CREATE OR REPLACE FUNCTION guard_leave_request() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    position_row leave_positions%ROWTYPE;
    configured_levels smallint;
    available numeric;
    reserved numeric;
    approved_count integer;
    linked_user text;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Leave requests are kept as history and cannot be deleted.' USING ERRCODE = '23514';
    END IF;

    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'pending' OR NEW.approved_levels <> 0 THEN
            RAISE EXCEPTION 'A leave request starts pending with no approvals.' USING ERRCODE = '23514';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM leave_types WHERE company_id = NEW.company_id AND id = NEW.leave_type_id AND status = 'Active') THEN
            RAISE EXCEPTION 'This leave type is withdrawn and accepts no new applications.' USING ERRCODE = '23514';
        END IF;
        SELECT * INTO position_row FROM leave_positions
        WHERE company_id = NEW.company_id AND id = NEW.leave_position_id
        FOR UPDATE;
        IF position_row.status IS DISTINCT FROM 'confirmed'
           OR position_row.period_start > NEW.start_date
           OR position_row.period_end < NEW.end_date THEN
            RAISE EXCEPTION 'A leave request must fall inside one confirmed balance period.' USING ERRCODE = '23514';
        END IF;
        SELECT approval_levels INTO configured_levels FROM leave_approval_settings WHERE company_id = NEW.company_id;
        IF configured_levels IS NULL OR configured_levels <> NEW.required_levels THEN
            RAISE EXCEPTION 'The request must snapshot the company leave approval levels.' USING ERRCODE = '23514';
        END IF;
        linked_user := employee_linked_user_id(NEW.company_id, NEW.employee_id);
        IF NEW.submission_channel = 'self' THEN
            IF linked_user IS DISTINCT FROM NEW.submitted_by_user_id
               OR NOT EXISTS (SELECT 1 FROM company_memberships WHERE company_id = NEW.company_id AND user_id = NEW.submitted_by_user_id AND status = 'active') THEN
                RAISE EXCEPTION 'A self-service request must be submitted by the employee''s own active account.' USING ERRCODE = '42501';
            END IF;
        ELSE
            IF NOT EXISTS (SELECT 1 FROM leave_request_submitters WHERE company_id = NEW.company_id AND user_id = NEW.submitted_by_user_id) THEN
                RAISE EXCEPTION 'HR-assisted submission needs the leave request submitter grant for this company.' USING ERRCODE = '42501';
            END IF;
            IF linked_user IS NOT DISTINCT FROM NEW.submitted_by_user_id THEN
                RAISE EXCEPTION 'An employee submits their own leave through self-service.' USING ERRCODE = '23514';
            END IF;
        END IF;
        IF EXISTS (
            SELECT 1 FROM attendance_periods
            WHERE company_id = NEW.company_id AND period_state = 'finalized'
              AND period_start <= NEW.end_date AND period_end >= NEW.start_date
        ) THEN
            RAISE EXCEPTION 'The requested dates are inside a finalized attendance period.' USING ERRCODE = '23514';
        END IF;
        SELECT position_row.proposed_amount + coalesce(sum(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0)
        INTO available
        FROM leave_position_movements
        WHERE company_id = NEW.company_id AND leave_position_id = NEW.leave_position_id AND counts_toward_balance;
        SELECT coalesce(sum(requested_days), 0) INTO reserved
        FROM leave_requests
        WHERE company_id = NEW.company_id AND leave_position_id = NEW.leave_position_id AND state = 'pending';
        IF NEW.requested_days > available - reserved THEN
            RAISE EXCEPTION 'The request exceeds the available confirmed balance after pending reservations.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.state = 'approved' AND NEW.state = 'cancelled' THEN
        IF ROW(NEW.id, NEW.company_id, NEW.employee_id, NEW.leave_type_id, NEW.leave_position_id, NEW.start_date, NEW.end_date,
               NEW.day_portion, NEW.requested_days, NEW.reason, NEW.required_levels, NEW.approved_levels, NEW.submission_channel,
               NEW.submitted_by_user_id, NEW.submitted_at, NEW.closed_by_user_id, NEW.closed_at, NEW.close_note, NEW.created_at)
           IS DISTINCT FROM
           ROW(OLD.id, OLD.company_id, OLD.employee_id, OLD.leave_type_id, OLD.leave_position_id, OLD.start_date, OLD.end_date,
               OLD.day_portion, OLD.requested_days, OLD.reason, OLD.required_levels, OLD.approved_levels, OLD.submission_channel,
               OLD.submitted_by_user_id, OLD.submitted_at, OLD.closed_by_user_id, OLD.closed_at, OLD.close_note, OLD.created_at) THEN
            RAISE EXCEPTION 'Cancellation changes only the state of the approved leave request.' USING ERRCODE = '23514';
        END IF;
        IF NOT approved_cancellation_exists(NEW.company_id, NEW.id) THEN
            RAISE EXCEPTION 'Approved leave is cancelled only through an approved cancellation request.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.state <> 'pending' THEN
        RAISE EXCEPTION 'A closed leave request cannot be changed.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'cancelled' THEN
        RAISE EXCEPTION 'A pending leave request is withdrawn, not cancelled.' USING ERRCODE = '23514';
    END IF;
    IF ROW(NEW.id, NEW.company_id, NEW.employee_id, NEW.leave_type_id, NEW.leave_position_id, NEW.start_date, NEW.end_date,
           NEW.day_portion, NEW.requested_days, NEW.reason, NEW.required_levels, NEW.submission_channel, NEW.submitted_by_user_id,
           NEW.submitted_at, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.company_id, OLD.employee_id, OLD.leave_type_id, OLD.leave_position_id, OLD.start_date, OLD.end_date,
           OLD.day_portion, OLD.requested_days, OLD.reason, OLD.required_levels, OLD.submission_channel, OLD.submitted_by_user_id,
           OLD.submitted_at, OLD.created_at) THEN
        RAISE EXCEPTION 'A submitted leave request keeps its submitted details.' USING ERRCODE = '23514';
    END IF;
    SELECT count(*) INTO approved_count FROM leave_request_approvals
    WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND decision = 'approved';
    IF NEW.approved_levels <> approved_count THEN
        RAISE EXCEPTION 'Approved levels must match the recorded approval steps.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'rejected' AND NOT EXISTS (
        SELECT 1 FROM leave_request_approvals
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND decision = 'rejected' AND acted_by_user_id = NEW.closed_by_user_id
    ) THEN
        RAISE EXCEPTION 'A rejection must be recorded as an approval step.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'withdrawn' THEN
        linked_user := employee_linked_user_id(NEW.company_id, NEW.employee_id);
        IF NEW.closed_by_user_id IS DISTINCT FROM NEW.submitted_by_user_id AND NEW.closed_by_user_id IS DISTINCT FROM linked_user THEN
            RAISE EXCEPTION 'Only the employee or the original submitter can withdraw a pending request.' USING ERRCODE = '42501';
        END IF;
    END IF;
    IF NEW.state = 'approved' THEN
        PERFORM 1 FROM leave_positions WHERE company_id = NEW.company_id AND id = NEW.leave_position_id FOR UPDATE;
        PERFORM assert_attendance_dates_open(NEW.company_id, NEW.start_date, NEW.end_date, 'The requested dates are now inside a finalized attendance period.');
    END IF;
    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION release_leave_request_days() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF (NEW.state IN ('rejected', 'withdrawn') AND OLD.state = 'pending')
       OR (NEW.state = 'cancelled' AND OLD.state = 'approved') THEN
        UPDATE leave_request_days SET active = false
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND active;
    END IF;
    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION check_leave_request_effects() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    snapshot_total numeric;
    slot_count integer;
    expected_slots integer;
    deduction leave_position_movements%ROWTYPE;
    reversal_count integer;
    reversal_amount numeric;
    reversal_target text;
BEGIN
    SELECT coalesce(sum(amount), 0), count(*) INTO snapshot_total, slot_count
    FROM leave_request_days
    WHERE company_id = NEW.company_id AND leave_request_id = NEW.id;
    expected_slots := (NEW.end_date - NEW.start_date + 1) * (CASE WHEN NEW.day_portion = 'full' THEN 2 ELSE 1 END);
    IF slot_count <> expected_slots OR snapshot_total <> NEW.requested_days THEN
        RAISE EXCEPTION 'The day snapshot must cover every requested slot and add up to the requested days.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO deduction FROM leave_position_movements
    WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND reverses_movement_id IS NULL;
    SELECT count(*), max(amount), max(reverses_movement_id) INTO reversal_count, reversal_amount, reversal_target
    FROM leave_position_movements
    WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND reverses_movement_id IS NOT NULL;
    IF NEW.state = 'approved' THEN
        IF deduction.id IS NULL OR deduction.amount <> NEW.requested_days OR reversal_count <> 0 THEN
            RAISE EXCEPTION 'An approved leave request needs exactly one deduction of its requested days and no reversal.' USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.state = 'cancelled' THEN
        IF deduction.id IS NULL OR deduction.amount <> NEW.requested_days
           OR reversal_count <> 1 OR reversal_amount <> NEW.requested_days OR reversal_target <> deduction.id
           OR NOT approved_cancellation_exists(NEW.company_id, NEW.id) THEN
            RAISE EXCEPTION 'A cancelled leave request needs its deduction, exactly one equal reversal, and an approved cancellation.' USING ERRCODE = '23514';
        END IF;
    ELSIF deduction.id IS NOT NULL OR reversal_count <> 0 THEN
        RAISE EXCEPTION 'Only an approved or cancelled leave request has balance movements.' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END;
$$;

CREATE OR REPLACE FUNCTION guard_leave_request_day() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    request_row leave_requests%ROWTYPE;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Leave request days are kept as history and cannot be deleted.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO request_row FROM leave_requests
    WHERE company_id = NEW.company_id AND id = NEW.leave_request_id;
    IF TG_OP = 'INSERT' THEN
        IF request_row.state IS DISTINCT FROM 'pending' OR NOT NEW.active THEN
            RAISE EXCEPTION 'Day slots are recorded only while submitting a request.' USING ERRCODE = '23514';
        END IF;
        IF NEW.leave_date < request_row.start_date OR NEW.leave_date > request_row.end_date THEN
            RAISE EXCEPTION 'A day slot must fall inside the requested dates.' USING ERRCODE = '23514';
        END IF;
        IF request_row.day_portion <> 'full' AND NEW.slot <> request_row.day_portion THEN
            RAISE EXCEPTION 'A half-day request records only its own half.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF ROW(NEW.company_id, NEW.leave_request_id, NEW.employee_id, NEW.leave_date, NEW.slot, NEW.day_kind, NEW.chargeable, NEW.amount, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.company_id, OLD.leave_request_id, OLD.employee_id, OLD.leave_date, OLD.slot, OLD.day_kind, OLD.chargeable, OLD.amount, OLD.created_at)
       OR NOT (OLD.active AND NOT NEW.active)
       OR request_row.state NOT IN ('rejected', 'withdrawn', 'cancelled') THEN
        RAISE EXCEPTION 'A day snapshot only becomes inactive when its request is rejected, withdrawn, or cancelled.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION guard_leave_cancellation_request() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    request_row leave_requests%ROWTYPE;
    linked_user text;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Cancellation requests are kept as history and cannot be deleted.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO request_row FROM leave_requests
    WHERE company_id = NEW.company_id AND id = NEW.leave_request_id
    FOR UPDATE;
    linked_user := employee_linked_user_id(NEW.company_id, NEW.employee_id);

    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'pending' THEN
            RAISE EXCEPTION 'A cancellation request starts pending.' USING ERRCODE = '23514';
        END IF;
        IF request_row.state IS DISTINCT FROM 'approved' THEN
            RAISE EXCEPTION 'Only approved leave can be cancelled. Withdraw a pending request instead.' USING ERRCODE = '23514';
        END IF;
        IF NEW.request_channel = 'self' THEN
            IF linked_user IS DISTINCT FROM NEW.requested_by_user_id
               OR NOT EXISTS (SELECT 1 FROM company_memberships WHERE company_id = NEW.company_id AND user_id = NEW.requested_by_user_id AND status = 'active') THEN
                RAISE EXCEPTION 'A self-service cancellation must come from the employee''s own active account.' USING ERRCODE = '42501';
            END IF;
        ELSE
            IF NOT EXISTS (SELECT 1 FROM leave_request_submitters WHERE company_id = NEW.company_id AND user_id = NEW.requested_by_user_id) THEN
                RAISE EXCEPTION 'HR-assisted cancellation needs the leave request submitter grant for this company.' USING ERRCODE = '42501';
            END IF;
            IF linked_user IS NOT DISTINCT FROM NEW.requested_by_user_id THEN
                RAISE EXCEPTION 'An employee requests cancellation of their own leave through self-service.' USING ERRCODE = '23514';
            END IF;
        END IF;
        IF EXISTS (
            SELECT 1 FROM attendance_periods
            WHERE company_id = NEW.company_id AND period_state = 'finalized'
              AND period_start <= request_row.end_date AND period_end >= request_row.start_date
        ) THEN
            RAISE EXCEPTION 'The leave dates are inside a finalized attendance period and cannot be cancelled.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.state <> 'pending' THEN
        RAISE EXCEPTION 'A decided cancellation request cannot be changed.' USING ERRCODE = '23514';
    END IF;
    IF ROW(NEW.id, NEW.company_id, NEW.leave_request_id, NEW.employee_id, NEW.request_channel, NEW.reason,
           NEW.requested_by_user_id, NEW.requested_at, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.company_id, OLD.leave_request_id, OLD.employee_id, OLD.request_channel, OLD.reason,
           OLD.requested_by_user_id, OLD.requested_at, OLD.created_at) THEN
        RAISE EXCEPTION 'A cancellation request keeps its requested details.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'pending' THEN
        RAISE EXCEPTION 'A pending cancellation request changes only by a decision or withdrawal.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'withdrawn' THEN
        IF NEW.closed_by_user_id IS DISTINCT FROM NEW.requested_by_user_id AND NEW.closed_by_user_id IS DISTINCT FROM linked_user THEN
            RAISE EXCEPTION 'Only the employee or the original requester can withdraw a cancellation request.' USING ERRCODE = '42501';
        END IF;
        RETURN NEW;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM leave_cancellation_reviewers WHERE company_id = NEW.company_id AND user_id = NEW.closed_by_user_id) THEN
        RAISE EXCEPTION 'The reviewer holds no leave cancellation reviewer grant for this company.' USING ERRCODE = '42501';
    END IF;
    IF NEW.closed_by_user_id = NEW.requested_by_user_id OR NEW.closed_by_user_id IS NOT DISTINCT FROM linked_user THEN
        RAISE EXCEPTION 'A reviewer cannot decide a cancellation they requested or one for their own leave.' USING ERRCODE = '42501';
    END IF;
    IF NEW.state = 'approved' THEN
        IF request_row.state IS DISTINCT FROM 'approved' THEN
            RAISE EXCEPTION 'The leave request is no longer approved.' USING ERRCODE = '23514';
        END IF;
        PERFORM 1 FROM leave_positions WHERE company_id = NEW.company_id AND id = request_row.leave_position_id FOR UPDATE;
        PERFORM assert_attendance_dates_open(NEW.company_id, request_row.start_date, request_row.end_date, 'The leave dates are now inside a finalized attendance period and cannot be cancelled.');
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_cancellation_requests_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_cancellation_requests
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_cancellation_request();

CREATE OR REPLACE FUNCTION guard_leave_position_movement() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    position_status text;
    original leave_position_movements%ROWTYPE;
    opposite_direction text;
    request_row leave_requests%ROWTYPE;
    opening numeric;
    available numeric;
    reserved numeric;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Leave movements are append-only. Record a reversal instead.' USING ERRCODE = '23514';
    END IF;
    SELECT status INTO position_status
    FROM leave_positions
    WHERE company_id = NEW.company_id AND id = NEW.leave_position_id
    FOR UPDATE;
    NEW.counts_toward_balance := position_status = 'confirmed';
    IF NEW.counts_toward_balance AND (NEW.direction NOT IN ('credit', 'debit') OR NEW.amount <= 0 OR NEW.reason IS NULL OR btrim(NEW.reason) = '') THEN
        RAISE EXCEPTION 'A movement on a confirmed position is a positive credit or debit with a reason.' USING ERRCODE = '23514';
    END IF;
    IF NEW.reverses_movement_id IS NOT NULL THEN
        SELECT * INTO original
        FROM leave_position_movements
        WHERE company_id = NEW.company_id AND id = NEW.reverses_movement_id;
        IF original.leave_position_id IS DISTINCT FROM NEW.leave_position_id THEN
            RAISE EXCEPTION 'The reversed movement must belong to this position.' USING ERRCODE = '23514';
        END IF;
        IF original.reverses_movement_id IS NOT NULL THEN
            RAISE EXCEPTION 'A reversal cannot itself be reversed.' USING ERRCODE = '23514';
        END IF;
        IF original.counts_toward_balance <> NEW.counts_toward_balance THEN
            RAISE EXCEPTION 'A movement recorded before confirmation cannot be reversed after confirmation. Record an adjustment instead.' USING ERRCODE = '23514';
        END IF;
        IF NEW.amount <> original.amount THEN
            RAISE EXCEPTION 'A reversal must have the same amount as the reversed movement.' USING ERRCODE = '23514';
        END IF;
        opposite_direction := (CASE original.direction WHEN 'credit' THEN 'debit' WHEN 'debit' THEN 'credit' END);
        IF opposite_direction IS NOT NULL AND NEW.direction <> opposite_direction THEN
            RAISE EXCEPTION 'A reversal must have the opposite direction of the reversed movement.' USING ERRCODE = '23514';
        END IF;
        IF original.leave_request_id IS NOT NULL AND NEW.leave_request_id IS DISTINCT FROM original.leave_request_id THEN
            RAISE EXCEPTION 'An approved leave deduction is reversed only by cancelling the leave request.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NEW.leave_request_id IS NOT NULL THEN
        SELECT * INTO request_row FROM leave_requests
        WHERE company_id = NEW.company_id AND id = NEW.leave_request_id;
        IF NEW.reverses_movement_id IS NULL THEN
            IF request_row.state IS DISTINCT FROM 'approved'
               OR NEW.direction <> 'debit'
               OR NEW.amount <> request_row.requested_days
               OR NOT NEW.counts_toward_balance THEN
                RAISE EXCEPTION 'A leave deduction is one debit of the requested days for an approved request.' USING ERRCODE = '23514';
            END IF;
        ELSE
            IF original.leave_request_id IS DISTINCT FROM NEW.leave_request_id
               OR request_row.state IS DISTINCT FROM 'cancelled'
               OR NOT approved_cancellation_exists(NEW.company_id, NEW.leave_request_id)
               OR NEW.direction <> 'credit'
               OR NEW.amount <> request_row.requested_days
               OR NOT NEW.counts_toward_balance THEN
                RAISE EXCEPTION 'A leave deduction is reversed once, in full, only for a cancelled request with an approved cancellation.' USING ERRCODE = '23514';
            END IF;
        END IF;
    END IF;
    IF NEW.counts_toward_balance AND NEW.direction = 'debit' THEN
        SELECT proposed_amount INTO opening FROM leave_positions WHERE company_id = NEW.company_id AND id = NEW.leave_position_id;
        SELECT opening + coalesce(sum(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) INTO available
        FROM leave_position_movements
        WHERE company_id = NEW.company_id AND leave_position_id = NEW.leave_position_id AND counts_toward_balance;
        SELECT coalesce(sum(requested_days), 0) INTO reserved
        FROM leave_requests
        WHERE company_id = NEW.company_id AND leave_position_id = NEW.leave_position_id AND state = 'pending';
        IF reserved > 0 AND NEW.amount > available - reserved THEN
            RAISE EXCEPTION 'This debit would reduce the confirmed balance below the days reserved by pending leave requests.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Leave cancellation schema is retained. Rollback is not authorized.');
    }
};
