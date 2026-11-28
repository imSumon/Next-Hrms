<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LEAVE-CORE-02: leave applications against confirmed balances. Requests
 * snapshot their chargeable half-day slots and approval levels at submission,
 * reserve while pending, and are deducted once by a debit movement on final
 * approval. Approvals are ordered with per-request maker-checker rules.
 * Rejection and withdrawal release the reservation. Reversing an approved
 * deduction is reserved for the later cancellation milestone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leave_approval_settings (
    company_id text NOT NULL,
    approval_levels smallint NOT NULL,
    updated_by_user_id text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT leave_approval_settings_pkey PRIMARY KEY (company_id),
    CONSTRAINT leave_approval_settings_levels_chk CHECK (approval_levels IN (1, 2)),
    CONSTRAINT leave_approval_settings_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_approval_settings_updated_by_fkey FOREIGN KEY (updated_by_user_id) REFERENCES users (id)
);

CREATE TABLE leave_approvers (
    company_id text NOT NULL,
    user_id text NOT NULL,
    approval_level smallint NOT NULL,
    authorized_at timestamptz NOT NULL,
    CONSTRAINT leave_approvers_pkey PRIMARY KEY (company_id, user_id, approval_level),
    CONSTRAINT leave_approvers_level_chk CHECK (approval_level IN (1, 2)),
    CONSTRAINT leave_approvers_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_approvers_user_id_fkey FOREIGN KEY (user_id) REFERENCES users (id)
);

CREATE TABLE leave_request_submitters (
    company_id text NOT NULL,
    user_id text NOT NULL,
    authorized_at timestamptz NOT NULL,
    CONSTRAINT leave_request_submitters_pkey PRIMARY KEY (company_id, user_id),
    CONSTRAINT leave_request_submitters_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_request_submitters_user_id_fkey FOREIGN KEY (user_id) REFERENCES users (id)
);

CREATE UNIQUE INDEX leave_positions_company_employee_type_id_unique
    ON leave_positions (company_id, employee_id, leave_type_id, id);

CREATE TABLE leave_requests (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    leave_type_id text NOT NULL,
    leave_position_id text NOT NULL,
    start_date date NOT NULL,
    end_date date NOT NULL,
    day_portion text NOT NULL,
    requested_days numeric NOT NULL,
    reason text NOT NULL,
    state text NOT NULL,
    required_levels smallint NOT NULL,
    approved_levels smallint NOT NULL DEFAULT 0,
    submission_channel text NOT NULL,
    submitted_by_user_id text NOT NULL,
    submitted_at timestamptz NOT NULL,
    closed_by_user_id text NULL,
    closed_at timestamptz NULL,
    close_note text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT leave_requests_pkey PRIMARY KEY (id),
    CONSTRAINT leave_requests_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT leave_requests_range_chk CHECK (end_date >= start_date),
    CONSTRAINT leave_requests_portion_chk CHECK (
        day_portion IN ('full', 'first_half', 'second_half')
        AND (day_portion = 'full' OR start_date = end_date)
    ),
    CONSTRAINT leave_requests_days_chk CHECK (requested_days > 0 AND requested_days * 2 = trunc(requested_days * 2)),
    CONSTRAINT leave_requests_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT leave_requests_state_chk CHECK (state IN ('pending', 'approved', 'rejected', 'withdrawn')),
    CONSTRAINT leave_requests_levels_chk CHECK (
        required_levels IN (1, 2)
        AND approved_levels BETWEEN 0 AND required_levels
        AND (state <> 'approved' OR approved_levels = required_levels)
        AND (state = 'approved' OR approved_levels < required_levels)
    ),
    CONSTRAINT leave_requests_channel_chk CHECK (submission_channel IN ('self', 'assisted')),
    CONSTRAINT leave_requests_closed_chk CHECK (
        (state = 'pending') = (closed_at IS NULL)
        AND (closed_at IS NULL) = (closed_by_user_id IS NULL)
        AND (state NOT IN ('rejected', 'withdrawn') OR (close_note IS NOT NULL AND btrim(close_note) <> ''))
    ),
    CONSTRAINT leave_requests_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT leave_requests_company_id_id_employee_unique UNIQUE (company_id, id, employee_id),
    CONSTRAINT leave_requests_company_id_id_position_unique UNIQUE (company_id, id, leave_position_id),
    CONSTRAINT leave_requests_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_requests_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT leave_requests_leave_type_fkey FOREIGN KEY (company_id, leave_type_id) REFERENCES leave_types (company_id, id),
    CONSTRAINT leave_requests_position_fkey FOREIGN KEY (company_id, employee_id, leave_type_id, leave_position_id)
        REFERENCES leave_positions (company_id, employee_id, leave_type_id, id),
    CONSTRAINT leave_requests_submitted_by_fkey FOREIGN KEY (submitted_by_user_id) REFERENCES users (id),
    CONSTRAINT leave_requests_closed_by_fkey FOREIGN KEY (closed_by_user_id) REFERENCES users (id)
);

CREATE INDEX leave_requests_pending_queue_idx ON leave_requests (company_id, approved_levels, submitted_at) WHERE state = 'pending';
CREATE INDEX leave_requests_pending_position_idx ON leave_requests (company_id, leave_position_id) WHERE state = 'pending';
CREATE INDEX leave_requests_employee_dates_idx ON leave_requests (company_id, employee_id, start_date);

CREATE TABLE leave_request_days (
    company_id text NOT NULL,
    leave_request_id text NOT NULL,
    employee_id text NOT NULL,
    leave_date date NOT NULL,
    slot text NOT NULL,
    day_kind text NOT NULL,
    chargeable boolean NOT NULL,
    amount numeric NOT NULL,
    active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL,
    CONSTRAINT leave_request_days_pkey PRIMARY KEY (company_id, leave_request_id, leave_date, slot),
    CONSTRAINT leave_request_days_slot_chk CHECK (slot IN ('first_half', 'second_half')),
    CONSTRAINT leave_request_days_kind_chk CHECK (day_kind IN ('working', 'weekly_off', 'holiday', 'roster_off')),
    CONSTRAINT leave_request_days_chargeable_chk CHECK (chargeable = (day_kind = 'working')),
    CONSTRAINT leave_request_days_amount_chk CHECK (amount = (CASE WHEN chargeable THEN 0.5 ELSE 0 END)),
    CONSTRAINT leave_request_days_request_fkey FOREIGN KEY (company_id, leave_request_id, employee_id)
        REFERENCES leave_requests (company_id, id, employee_id)
);

CREATE UNIQUE INDEX leave_request_days_active_chargeable_slot_unique
    ON leave_request_days (company_id, employee_id, leave_date, slot)
    WHERE active AND chargeable;

CREATE INDEX leave_request_days_employee_date_idx
    ON leave_request_days (company_id, employee_id, leave_date);

CREATE TABLE leave_request_approvals (
    id text NOT NULL,
    company_id text NOT NULL,
    leave_request_id text NOT NULL,
    approval_level smallint NOT NULL,
    decision text NOT NULL,
    note text NOT NULL,
    acted_by_user_id text NOT NULL,
    acted_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL,
    CONSTRAINT leave_request_approvals_pkey PRIMARY KEY (id),
    CONSTRAINT leave_request_approvals_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT leave_request_approvals_level_chk CHECK (approval_level IN (1, 2)),
    CONSTRAINT leave_request_approvals_decision_chk CHECK (decision IN ('approved', 'rejected')),
    CONSTRAINT leave_request_approvals_note_chk CHECK (btrim(note) <> ''),
    CONSTRAINT leave_request_approvals_step_unique UNIQUE (company_id, leave_request_id, approval_level),
    CONSTRAINT leave_request_approvals_request_fkey FOREIGN KEY (company_id, leave_request_id) REFERENCES leave_requests (company_id, id),
    CONSTRAINT leave_request_approvals_actor_fkey FOREIGN KEY (acted_by_user_id) REFERENCES users (id)
);

ALTER TABLE leave_position_movements
    ADD COLUMN leave_request_id text NULL,
    ADD CONSTRAINT leave_position_movements_request_fkey FOREIGN KEY (company_id, leave_request_id, leave_position_id)
        REFERENCES leave_requests (company_id, id, leave_position_id);

CREATE UNIQUE INDEX leave_position_movements_one_deduction_per_request
    ON leave_position_movements (company_id, leave_request_id)
    WHERE leave_request_id IS NOT NULL AND reverses_movement_id IS NULL;

CREATE FUNCTION employee_linked_user_id(p_company_id text, p_employee_id text) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT user_id FROM company_memberships
    WHERE company_id = p_company_id AND employee_id = p_employee_id
    LIMIT 1
$$;

CREATE FUNCTION guard_leave_request() RETURNS trigger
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

    IF OLD.state <> 'pending' THEN
        RAISE EXCEPTION 'A closed leave request cannot be changed.' USING ERRCODE = '23514';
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
        IF EXISTS (
            SELECT 1 FROM attendance_periods
            WHERE company_id = NEW.company_id AND period_state = 'finalized'
              AND period_start <= NEW.end_date AND period_end >= NEW.start_date
        ) THEN
            RAISE EXCEPTION 'The requested dates are now inside a finalized attendance period.' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_requests_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_requests
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_request();

CREATE FUNCTION release_leave_request_days() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.state IN ('rejected', 'withdrawn') AND OLD.state = 'pending' THEN
        UPDATE leave_request_days SET active = false
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND active;
    END IF;
    RETURN NULL;
END;
$$;

CREATE TRIGGER leave_requests_release_days
    AFTER UPDATE ON leave_requests
    FOR EACH ROW
    EXECUTE FUNCTION release_leave_request_days();

CREATE FUNCTION check_leave_request_effects() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    snapshot_total numeric;
    slot_count integer;
    expected_slots integer;
    deduction_amount numeric;
BEGIN
    SELECT coalesce(sum(amount), 0), count(*) INTO snapshot_total, slot_count
    FROM leave_request_days
    WHERE company_id = NEW.company_id AND leave_request_id = NEW.id;
    expected_slots := (NEW.end_date - NEW.start_date + 1) * (CASE WHEN NEW.day_portion = 'full' THEN 2 ELSE 1 END);
    IF slot_count <> expected_slots OR snapshot_total <> NEW.requested_days THEN
        RAISE EXCEPTION 'The day snapshot must cover every requested slot and add up to the requested days.' USING ERRCODE = '23514';
    END IF;
    IF NEW.state = 'approved' THEN
        SELECT amount INTO deduction_amount FROM leave_position_movements
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND reverses_movement_id IS NULL;
        IF deduction_amount IS NULL OR deduction_amount <> NEW.requested_days THEN
            RAISE EXCEPTION 'An approved leave request needs exactly one deduction of its requested days.' USING ERRCODE = '23514';
        END IF;
    ELSIF EXISTS (
        SELECT 1 FROM leave_position_movements
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.id AND reverses_movement_id IS NULL
    ) THEN
        RAISE EXCEPTION 'Only an approved leave request has a deduction.' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END;
$$;

CREATE CONSTRAINT TRIGGER leave_requests_effects_check
    AFTER INSERT OR UPDATE ON leave_requests
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW
    EXECUTE FUNCTION check_leave_request_effects();

CREATE FUNCTION guard_leave_request_day() RETURNS trigger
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
       OR request_row.state NOT IN ('rejected', 'withdrawn') THEN
        RAISE EXCEPTION 'A day snapshot only becomes inactive when its request is rejected or withdrawn.' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_request_days_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_request_days
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_request_day();

CREATE FUNCTION guard_leave_request_approval() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    request_row leave_requests%ROWTYPE;
    first_approver text;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Approval actions are append-only.' USING ERRCODE = '23514';
    END IF;
    SELECT * INTO request_row FROM leave_requests
    WHERE company_id = NEW.company_id AND id = NEW.leave_request_id
    FOR UPDATE;
    IF request_row.state IS DISTINCT FROM 'pending' THEN
        RAISE EXCEPTION 'Only a pending leave request can be approved or rejected.' USING ERRCODE = '23514';
    END IF;
    IF NEW.approval_level <> request_row.approved_levels + 1 OR NEW.approval_level > request_row.required_levels THEN
        RAISE EXCEPTION 'Approval steps must be taken in order.' USING ERRCODE = '23514';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM leave_approvers
        WHERE company_id = NEW.company_id AND user_id = NEW.acted_by_user_id AND approval_level = NEW.approval_level
    ) THEN
        RAISE EXCEPTION 'The approver holds no leave approver grant for this level in this company.' USING ERRCODE = '42501';
    END IF;
    IF NEW.acted_by_user_id = request_row.submitted_by_user_id
       OR NEW.acted_by_user_id IS NOT DISTINCT FROM employee_linked_user_id(NEW.company_id, request_row.employee_id) THEN
        RAISE EXCEPTION 'An approver cannot act on a request they submitted or their own leave.' USING ERRCODE = '42501';
    END IF;
    IF NEW.approval_level = 2 THEN
        SELECT acted_by_user_id INTO first_approver FROM leave_request_approvals
        WHERE company_id = NEW.company_id AND leave_request_id = NEW.leave_request_id AND approval_level = 1;
        IF first_approver = NEW.acted_by_user_id THEN
            RAISE EXCEPTION 'The level-2 approver must differ from the level-1 approver.' USING ERRCODE = '42501';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_request_approvals_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_request_approvals
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_request_approval();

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
        IF original.leave_request_id IS NOT NULL THEN
            RAISE EXCEPTION 'An approved leave deduction is reversed only by cancelling the leave request.' USING ERRCODE = '23514';
        END IF;
    END IF;
    IF NEW.leave_request_id IS NOT NULL THEN
        SELECT * INTO request_row FROM leave_requests
        WHERE company_id = NEW.company_id AND id = NEW.leave_request_id;
        IF NEW.reverses_movement_id IS NOT NULL
           OR request_row.state IS DISTINCT FROM 'approved'
           OR NEW.direction <> 'debit'
           OR NEW.amount <> request_row.requested_days
           OR NOT NEW.counts_toward_balance THEN
            RAISE EXCEPTION 'A leave deduction is one debit of the requested days for an approved request.' USING ERRCODE = '23514';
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
        throw new RuntimeException('Leave application schema is retained. Rollback is not authorized.');
    }
};
