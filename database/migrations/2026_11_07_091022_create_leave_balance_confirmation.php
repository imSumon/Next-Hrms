<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LEAVE-CORE-01: confirmed leave balances. A separate company-scoped confirmer
 * grant confirms a proposed position (maker-checker against the recorder and
 * the last material editor). Confirmed positions and all movements are
 * append-only; confirmed-balance arithmetic counts only credit/debit movements
 * recorded after confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE leave_balance_confirmers (
    company_id text NOT NULL,
    user_id text NOT NULL,
    authorized_at timestamptz NOT NULL,
    CONSTRAINT leave_balance_confirmers_pkey PRIMARY KEY (company_id, user_id),
    CONSTRAINT leave_balance_confirmers_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT leave_balance_confirmers_user_id_fkey FOREIGN KEY (user_id) REFERENCES users (id)
);

ALTER TABLE leave_positions
    ADD COLUMN recorded_by_user_id text NULL,
    ADD COLUMN last_edited_by_user_id text NULL,
    ADD COLUMN confirmation_note text NULL,
    ADD CONSTRAINT leave_positions_recorded_by_fkey FOREIGN KEY (recorded_by_user_id) REFERENCES users (id),
    ADD CONSTRAINT leave_positions_last_edited_by_fkey FOREIGN KEY (last_edited_by_user_id) REFERENCES users (id),
    ADD CONSTRAINT leave_positions_confirmation_actor_fkey FOREIGN KEY (confirmation_actor_id) REFERENCES users (id),
    DROP CONSTRAINT leave_positions_status_chk,
    DROP CONSTRAINT leave_positions_confirmation_unused_chk;

ALTER TABLE leave_positions
    ADD CONSTRAINT leave_positions_status_chk CHECK (status IN ('proposed', 'excepted', 'confirmed')),
    ADD CONSTRAINT leave_positions_confirmation_chk CHECK (
        CASE WHEN status = 'confirmed' THEN
            confirmation_recorded_at IS NOT NULL
            AND confirmation_actor_id IS NOT NULL
            AND confirmation_decision = 'confirmed'
            AND confirmation_note IS NOT NULL AND btrim(confirmation_note) <> ''
            AND period_start IS NOT NULL AND period_end IS NOT NULL AND period_end >= period_start
            AND recorded_by_user_id IS NOT NULL
            AND confirmation_actor_id <> recorded_by_user_id
            AND confirmation_actor_id IS DISTINCT FROM last_edited_by_user_id
        ELSE
            confirmation_recorded_at IS NULL
            AND confirmation_actor_id IS NULL
            AND confirmation_decision IS NULL
            AND confirmation_note IS NULL
        END
    );

CREATE INDEX leave_positions_confirmed_lookup_idx
    ON leave_positions (company_id, employee_id, leave_type_id, period_start)
    WHERE status = 'confirmed';

CREATE FUNCTION guard_leave_position() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'confirmed' THEN
            RAISE EXCEPTION 'A confirmed leave position cannot be deleted.' USING ERRCODE = '23514';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status = 'confirmed' THEN
            RAISE EXCEPTION 'A leave position becomes confirmed only through confirmation.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.status = 'confirmed' THEN
        RAISE EXCEPTION 'A confirmed leave position cannot be changed. Record an adjustment movement instead.' USING ERRCODE = '23514';
    END IF;
    IF NEW.status = 'confirmed' THEN
        IF OLD.status <> 'proposed' THEN
            RAISE EXCEPTION 'Only a proposed leave position can be confirmed.' USING ERRCODE = '23514';
        END IF;
        IF ROW(NEW.company_id, NEW.employee_id, NEW.leave_type_id, NEW.proposed_amount, NEW.period_label, NEW.period_start, NEW.period_end,
               NEW.source_evidence, NEW.stated_basis, NEW.variance, NEW.reconciliation_result, NEW.recorded_by_user_id, NEW.last_edited_by_user_id)
           IS DISTINCT FROM
           ROW(OLD.company_id, OLD.employee_id, OLD.leave_type_id, OLD.proposed_amount, OLD.period_label, OLD.period_start, OLD.period_end,
               OLD.source_evidence, OLD.stated_basis, OLD.variance, OLD.reconciliation_result, OLD.recorded_by_user_id, OLD.last_edited_by_user_id) THEN
            RAISE EXCEPTION 'Confirmation cannot change the recorded position.' USING ERRCODE = '23514';
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM leave_balance_confirmers grant_row
            WHERE grant_row.company_id = NEW.company_id AND grant_row.user_id = NEW.confirmation_actor_id
        ) THEN
            RAISE EXCEPTION 'The confirming user holds no leave balance confirmer grant for this company.' USING ERRCODE = '42501';
        END IF;
        PERFORM pg_advisory_xact_lock(hashtext('leave-position|' || NEW.company_id || '|' || NEW.employee_id || '|' || NEW.leave_type_id)::bigint);
        IF EXISTS (
            SELECT 1 FROM leave_positions existing
            WHERE existing.company_id = NEW.company_id
              AND existing.employee_id = NEW.employee_id
              AND existing.leave_type_id = NEW.leave_type_id
              AND existing.status = 'confirmed'
              AND existing.id <> NEW.id
              AND existing.period_start <= NEW.period_end
              AND existing.period_end >= NEW.period_start
        ) THEN
            RAISE EXCEPTION 'A confirmed position for this employee and leave type already covers part of this period.' USING ERRCODE = '23P01';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_positions_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_positions
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_position();

ALTER TABLE leave_position_movements
    ADD COLUMN counts_toward_balance boolean NOT NULL DEFAULT false,
    ADD COLUMN reason text NULL,
    ADD CONSTRAINT leave_position_movements_not_self_reversal_chk CHECK (reverses_movement_id IS NULL OR reverses_movement_id <> id),
    ADD CONSTRAINT leave_position_movements_counted_chk CHECK (
        NOT counts_toward_balance
        OR (direction IN ('credit', 'debit') AND amount > 0 AND reason IS NOT NULL AND btrim(reason) <> '')
    );

CREATE UNIQUE INDEX leave_position_movements_single_reversal
    ON leave_position_movements (company_id, reverses_movement_id)
    WHERE reverses_movement_id IS NOT NULL;

CREATE FUNCTION guard_leave_position_movement() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    position_status text;
    original leave_position_movements%ROWTYPE;
    opposite_direction text;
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
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER leave_position_movements_guard
    BEFORE INSERT OR UPDATE OR DELETE ON leave_position_movements
    FOR EACH ROW
    EXECUTE FUNCTION guard_leave_position_movement();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Leave balance confirmation schema is retained. Rollback is not authorized.');
    }
};
