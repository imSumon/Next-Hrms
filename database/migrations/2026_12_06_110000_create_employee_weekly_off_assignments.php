<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GAP-P1-WO-01 (D-P1-B, PO 2026-12-05): effective-dated employee weekly-off
 * assignments with company-default fallback.
 *
 * - weekdays is a bitmask of Carbon::dayOfWeek (bit 0 = Sunday ... bit 6 =
 *   Saturday). 0 means an explicit "no weekly off" for the period; the company
 *   weekly-off rules are then not used for that employee.
 * - Periods of one employee never overlap (trigger, SQLSTATE 23P01, same
 *   pattern as attendance_weekly_off_rules).
 * - attendance_day_result_versions.overridden_calendar_day_kind records when a
 *   published roster entry wins on a date the calendar (holiday, employee or
 *   company weekly off) classifies as non-working, so the holiday or weekly-off
 *   entitlement is never silently lost. NULL on every other day, so existing
 *   versions stay equal to their recalculation.
 *
 * Additive only; no existing row is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

CREATE TABLE employee_weekly_off_assignments (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    weekdays smallint NOT NULL,
    effective_from date NOT NULL,
    effective_to date NULL,
    reason text NOT NULL,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT employee_weekly_off_assignments_pkey PRIMARY KEY (id),
    CONSTRAINT employee_weekly_off_assignments_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT employee_weekly_off_assignments_weekdays_chk CHECK (weekdays BETWEEN 0 AND 127),
    CONSTRAINT employee_weekly_off_assignments_range_chk CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT employee_weekly_off_assignments_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT employee_weekly_off_assignments_start_unique UNIQUE (company_id, employee_id, effective_from),
    CONSTRAINT employee_weekly_off_assignments_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT employee_weekly_off_assignments_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT employee_weekly_off_assignments_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT employee_weekly_off_assignments_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id)
);

CREATE INDEX employee_weekly_off_assignments_lookup_idx
    ON employee_weekly_off_assignments (company_id, employee_id, effective_from);

CREATE FUNCTION reject_overlapping_employee_weekly_off() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('employee-weekly-off|' || NEW.company_id || '|' || NEW.employee_id)::bigint);
    IF EXISTS (
        SELECT 1
        FROM employee_weekly_off_assignments existing
        WHERE existing.company_id = NEW.company_id
          AND existing.employee_id = NEW.employee_id
          AND existing.id <> NEW.id
          AND existing.effective_from <= COALESCE(NEW.effective_to, 'infinity'::date)
          AND COALESCE(existing.effective_to, 'infinity'::date) >= NEW.effective_from
    ) THEN
        RAISE EXCEPTION 'Weekly-off assignments of the same employee cannot overlap.' USING ERRCODE = '23P01';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER employee_weekly_off_assignments_no_overlap
    BEFORE INSERT OR UPDATE ON employee_weekly_off_assignments
    FOR EACH ROW
    EXECUTE FUNCTION reject_overlapping_employee_weekly_off();

ALTER TABLE attendance_day_result_versions
    ADD COLUMN overridden_calendar_day_kind text NULL,
    ADD CONSTRAINT attendance_day_result_versions_overridden_calendar_chk CHECK (
        overridden_calendar_day_kind IS NULL OR overridden_calendar_day_kind IN ('holiday', 'weekly_off')
    );
SQL);
    }

    public function down(): void
    {
        if (DB::table('employee_weekly_off_assignments')->exists()
            || DB::table('attendance_day_result_versions')->whereNotNull('overridden_calendar_day_kind')->exists()) {
            throw new RuntimeException('Employee weekly-off assignments or recorded calendar overrides exist. Rollback never deletes them.');
        }
        DB::unprepared(<<<'SQL'
ALTER TABLE attendance_day_result_versions
    DROP CONSTRAINT attendance_day_result_versions_overridden_calendar_chk,
    DROP COLUMN overridden_calendar_day_kind;
DROP TRIGGER employee_weekly_off_assignments_no_overlap ON employee_weekly_off_assignments;
DROP FUNCTION reject_overlapping_employee_weekly_off();
DROP TABLE employee_weekly_off_assignments;
SQL);
    }
};
