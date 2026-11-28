<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-CALENDAR-01: company holidays, working-day exceptions and effective-dated
 * weekly-off rules. Additive only: existing policies and results keep working,
 * and existing result versions keep day_kind NULL (recorded before the calendar).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE attendance_calendar_days (
    id text NOT NULL,
    company_id text NOT NULL,
    calendar_date date NOT NULL,
    day_kind text NOT NULL,
    name text NOT NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_calendar_days_pkey PRIMARY KEY (id),
    CONSTRAINT attendance_calendar_days_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT attendance_calendar_days_kind_chk CHECK (day_kind IN ('holiday', 'working_day')),
    CONSTRAINT attendance_calendar_days_name_chk CHECK (btrim(name) <> ''),
    CONSTRAINT attendance_calendar_days_company_date_unique UNIQUE (company_id, calendar_date),
    CONSTRAINT attendance_calendar_days_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT attendance_calendar_days_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id)
);

CREATE TABLE attendance_weekly_off_rules (
    id text NOT NULL,
    company_id text NOT NULL,
    weekday smallint NOT NULL,
    effective_from date NOT NULL,
    effective_to date NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT attendance_weekly_off_rules_pkey PRIMARY KEY (id),
    CONSTRAINT attendance_weekly_off_rules_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT attendance_weekly_off_rules_weekday_chk CHECK (weekday BETWEEN 0 AND 6),
    CONSTRAINT attendance_weekly_off_rules_range_chk CHECK (effective_to IS NULL OR effective_to >= effective_from),
    CONSTRAINT attendance_weekly_off_rules_start_unique UNIQUE (company_id, weekday, effective_from),
    CONSTRAINT attendance_weekly_off_rules_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT attendance_weekly_off_rules_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id)
);

CREATE INDEX attendance_weekly_off_rules_company_weekday_idx
    ON attendance_weekly_off_rules (company_id, weekday, effective_from);

CREATE FUNCTION reject_overlapping_weekly_off_rule() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    PERFORM pg_advisory_xact_lock(hashtext('weekly-off|' || NEW.company_id)::bigint);
    IF EXISTS (
        SELECT 1
        FROM attendance_weekly_off_rules existing
        WHERE existing.company_id = NEW.company_id
          AND existing.weekday = NEW.weekday
          AND existing.id <> NEW.id
          AND existing.effective_from <= COALESCE(NEW.effective_to, 'infinity'::date)
          AND COALESCE(existing.effective_to, 'infinity'::date) >= NEW.effective_from
    ) THEN
        RAISE EXCEPTION 'Weekly-off rules for the same weekday cannot overlap.' USING ERRCODE = '23P01';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER attendance_weekly_off_rules_no_overlap
    BEFORE INSERT OR UPDATE ON attendance_weekly_off_rules
    FOR EACH ROW
    EXECUTE FUNCTION reject_overlapping_weekly_off_rule();

ALTER TABLE attendance_policies
    ADD COLUMN holiday_status_code text NULL,
    ADD COLUMN holiday_attended_status_code text NULL,
    ADD CONSTRAINT attendance_policies_holiday_status_chk CHECK (holiday_status_code IS NULL OR btrim(holiday_status_code) <> ''),
    ADD CONSTRAINT attendance_policies_holiday_attended_status_chk CHECK (
        holiday_attended_status_code IS NULL
        OR (btrim(holiday_attended_status_code) <> '' AND holiday_status_code IS NOT NULL)
    );

ALTER TABLE attendance_day_result_versions
    ADD COLUMN day_kind text NULL,
    ADD CONSTRAINT attendance_day_result_versions_day_kind_chk CHECK (
        day_kind IS NULL OR day_kind IN ('working', 'weekly_off', 'holiday', 'roster_off')
    );
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Company attendance calendar schema is retained. Rollback is not authorized.');
    }
};
