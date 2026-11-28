<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-WINDOW-02B-1 (POL-03, B1-B7): effective-dated company-default punch
 * windows. A shift version without punch margins uses the default in force on
 * the attendance date; margins still override it and imported legacy roster
 * windows still win over both.
 *
 * Additive only. Exactly three triggers:
 *  a) defaults are immutable except for ending them earlier, and never deleted;
 *  b) effective periods of one company never overlap;
 *  c) a company's attendance timezone cannot change once attendance has been
 *     calculated for it (B5). It takes the same advisory key as
 *     App\Attendance\AttendanceLocks::periodKey() exclusively, so it waits for
 *     in-flight result writers, which hold that key shared.
 * Both window boundaries stay inclusive (B7); the shape check keeps every
 * window shorter than 24 hours, so consecutive default windows never share a
 * second.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

CREATE TABLE attendance_punch_window_defaults (
    id text NOT NULL,
    company_id text NOT NULL,
    opens_at time(0) without time zone NOT NULL,
    closes_at time(0) without time zone NOT NULL,
    closes_next_day boolean NOT NULL,
    effective_from date NOT NULL,
    effective_to date NULL,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_punch_window_defaults_pkey PRIMARY KEY (id),
    CONSTRAINT attendance_punch_window_defaults_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT attendance_punch_window_defaults_shape_chk CHECK (
        (closes_next_day AND closes_at < opens_at)
        OR (NOT closes_next_day AND closes_at > opens_at)
    ),
    CONSTRAINT attendance_punch_window_defaults_range_chk CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT attendance_punch_window_defaults_start_unique UNIQUE (company_id, effective_from),
    CONSTRAINT attendance_punch_window_defaults_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT attendance_punch_window_defaults_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT attendance_punch_window_defaults_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id)
);

CREATE INDEX attendance_punch_window_defaults_company_from_idx
    ON attendance_punch_window_defaults (company_id, effective_from);

CREATE FUNCTION guard_punch_window_default() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'A company punch-window default cannot be deleted.' USING ERRCODE = '55000';
    END IF;
    IF NEW.id IS DISTINCT FROM OLD.id
        OR NEW.company_id IS DISTINCT FROM OLD.company_id
        OR NEW.opens_at IS DISTINCT FROM OLD.opens_at
        OR NEW.closes_at IS DISTINCT FROM OLD.closes_at
        OR NEW.closes_next_day IS DISTINCT FROM OLD.closes_next_day
        OR NEW.effective_from IS DISTINCT FROM OLD.effective_from
        OR NEW.created_by_user_id IS DISTINCT FROM OLD.created_by_user_id
        OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'Only the end date of a company punch-window default can change.' USING ERRCODE = '55000';
    END IF;
    IF NEW.effective_to IS NOT DISTINCT FROM OLD.effective_to THEN
        RETURN NEW;
    END IF;
    IF NEW.effective_to IS NULL OR (OLD.effective_to IS NOT NULL AND NEW.effective_to > OLD.effective_to) THEN
        RAISE EXCEPTION 'A company punch-window default can only be ended earlier.' USING ERRCODE = '55000';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_punch_window_defaults_a_guard
    BEFORE UPDATE OR DELETE ON attendance_punch_window_defaults
    FOR EACH ROW
    EXECUTE FUNCTION guard_punch_window_default();

CREATE FUNCTION reject_overlapping_punch_window_default() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('punch-window-default|' || NEW.company_id)::bigint);
    IF EXISTS (
        SELECT 1
        FROM attendance_punch_window_defaults existing
        WHERE existing.company_id = NEW.company_id
          AND existing.id <> NEW.id
          AND existing.effective_from <= COALESCE(NEW.effective_to, 'infinity'::date)
          AND COALESCE(existing.effective_to, 'infinity'::date) >= NEW.effective_from
    ) THEN
        RAISE EXCEPTION 'Company punch-window defaults cannot overlap.' USING ERRCODE = '23P01';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_punch_window_defaults_b_no_overlap
    BEFORE INSERT OR UPDATE ON attendance_punch_window_defaults
    FOR EACH ROW
    EXECUTE FUNCTION reject_overlapping_punch_window_default();

CREATE FUNCTION reject_locked_timezone_change() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('attendance-period|' || OLD.company_id)::bigint);
    IF EXISTS (SELECT 1 FROM attendance_day_results r WHERE r.company_id = OLD.company_id) THEN
        RAISE EXCEPTION 'The attendance timezone cannot change after attendance has been calculated for this company.' USING ERRCODE = '55000';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_policies_timezone_lock
    BEFORE UPDATE OF timezone ON attendance_policies
    FOR EACH ROW
    WHEN (OLD.timezone IS DISTINCT FROM NEW.timezone)
    EXECUTE FUNCTION reject_locked_timezone_change();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Company punch-window defaults are retained. Rollback is not authorized; use a reviewed forward migration.');
    }
};
