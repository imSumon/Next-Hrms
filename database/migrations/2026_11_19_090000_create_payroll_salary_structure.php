<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PAY-M1a: payroll salary-structure foundation (source only at this gate).
 *
 * Frozen design: docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md sections 14-17,
 * with the section 16 Option D declared-line-count amendment. No transaction ID
 * or timestamp equality is used as a guard; created_at is audit metadata only.
 *
 * - pay_components: each company's earning/deduction catalogue (PAY-Q7). Code,
 *   kind and calculation never change; deactivation is one-way.
 * - employee_salary_assignments: versioned salary per employee over the
 *   half-open interval [effective_from, effective_to) (DQ-1), linked to an
 *   employment episode (DQ-3). Non-voided versions never overlap (exclusion
 *   constraint, requires btree_gist from 2026_11_14_150000). The only permitted
 *   updates are closing an open version once, or voiding the latest non-voided
 *   version (DQ-2 as amended). Nothing reopens, un-voids or reactivates a
 *   version; restoring a salary is always an explicit new version.
 * - employee_salary_assignment_lines: monthly amount per component, numeric(14,2)
 *   (PAY-Q5). Each assignment declares line_count; a line insert locks the
 *   parent row and is refused once that many lines exist. Lines never change.
 * - A deferred constraint trigger requires, at commit (or when a service forces
 *   SET CONSTRAINTS ... IMMEDIATE), exactly line_count lines and at least one
 *   earning line (SQLSTATE 23514).
 * - The grant CHECK keeps all ten existing keys and adds manage_salary_structure.
 *
 * Guards raise SQLSTATE P0001. Deletes and truncation are refused everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist') THEN
        RAISE EXCEPTION 'PAY-M1a requires the btree_gist extension (installed by migration 2026_11_14_150000_enable_btree_gist_extension). It was not created here.';
    END IF;
END
$$;

-- ---------------------------------------------------------------------------
-- pay_components
-- ---------------------------------------------------------------------------
CREATE TABLE pay_components (
    id text NOT NULL,
    company_id text NOT NULL,
    code text NOT NULL,
    name text NOT NULL,
    kind text NOT NULL,
    calculation text NOT NULL,
    display_order integer NOT NULL DEFAULT 0,
    active boolean NOT NULL DEFAULT true,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    deactivated_by_user_id text NULL,
    deactivated_at timestamptz NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT pay_components_pkey PRIMARY KEY (id),
    CONSTRAINT pay_components_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT pay_components_code_chk CHECK (code ~ '^[A-Z][A-Z0-9_]{1,29}$'),
    CONSTRAINT pay_components_name_chk CHECK (btrim(name) <> ''),
    CONSTRAINT pay_components_kind_chk CHECK (kind IN ('earning', 'deduction')),
    CONSTRAINT pay_components_calculation_chk CHECK (calculation IN ('fixed_monthly', 'prorated_by_payable_days')),
    CONSTRAINT pay_components_deduction_fixed_chk CHECK (kind <> 'deduction' OR calculation = 'fixed_monthly'),
    CONSTRAINT pay_components_display_order_chk CHECK (display_order >= 0),
    CONSTRAINT pay_components_deactivation_chk CHECK (
        (active AND deactivated_at IS NULL AND deactivated_by_user_id IS NULL)
        OR (NOT active AND deactivated_at IS NOT NULL AND deactivated_by_user_id IS NOT NULL)
    ),
    CONSTRAINT pay_components_company_code_unique UNIQUE (company_id, code),
    CONSTRAINT pay_components_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT pay_components_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT pay_components_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT pay_components_deactivated_by_fkey FOREIGN KEY (deactivated_by_user_id) REFERENCES users (id)
);

CREATE FUNCTION pay_components_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Pay components cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Pay components cannot be deleted; deactivate them instead.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NOT NEW.active OR NEW.deactivated_at IS NOT NULL OR NEW.deactivated_by_user_id IS NOT NULL THEN
            RAISE EXCEPTION 'A new pay component must be active.' USING ERRCODE = 'P0001';
        END IF;
        NEW.created_at := now();
        NEW.updated_at := now();
        RETURN NEW;
    END IF;
    IF (to_jsonb(NEW) - ARRAY['name', 'display_order', 'active', 'deactivated_by_user_id', 'deactivated_at', 'updated_at'])
       IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['name', 'display_order', 'active', 'deactivated_by_user_id', 'deactivated_at', 'updated_at']) THEN
        RAISE EXCEPTION 'A pay component''s company, code, kind, calculation and creation details cannot change.' USING ERRCODE = 'P0001';
    END IF;
    IF NOT OLD.active AND (
        NEW.active
        OR NEW.deactivated_at IS DISTINCT FROM OLD.deactivated_at
        OR NEW.deactivated_by_user_id IS DISTINCT FROM OLD.deactivated_by_user_id
    ) THEN
        RAISE EXCEPTION 'A deactivated pay component cannot be reactivated or have its deactivation changed.' USING ERRCODE = 'P0001';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END
$$;

CREATE TRIGGER pay_components_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON pay_components
    FOR EACH ROW EXECUTE FUNCTION pay_components_guard();

CREATE TRIGGER pay_components_guard_truncate
    BEFORE TRUNCATE ON pay_components
    FOR EACH STATEMENT EXECUTE FUNCTION pay_components_guard();

-- ---------------------------------------------------------------------------
-- employee_salary_assignments
-- ---------------------------------------------------------------------------
CREATE TABLE employee_salary_assignments (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    employment_episode_id text NOT NULL,
    version integer NOT NULL,
    previous_assignment_id text NULL,
    effective_from date NOT NULL,
    effective_to date NULL,
    currency text NOT NULL DEFAULT 'BDT',
    source text NOT NULL,
    reason text NOT NULL,
    line_count integer NOT NULL,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    closed_by_user_id text NULL,
    closed_at timestamptz NULL,
    voided_by_user_id text NULL,
    voided_at timestamptz NULL,
    void_reason text NULL,
    CONSTRAINT employee_salary_assignments_pkey PRIMARY KEY (id),
    CONSTRAINT employee_salary_assignments_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT employee_salary_assignments_version_chk CHECK (version >= 1),
    CONSTRAINT employee_salary_assignments_line_count_chk CHECK (line_count >= 1),
    CONSTRAINT employee_salary_assignments_interval_chk CHECK (effective_to IS NULL OR effective_to > effective_from),
    CONSTRAINT employee_salary_assignments_currency_chk CHECK (currency = 'BDT'),
    CONSTRAINT employee_salary_assignments_source_chk CHECK (source IN ('manual', 'uat_fixture', 'migration')),
    CONSTRAINT employee_salary_assignments_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT employee_salary_assignments_previous_chk CHECK (
        previous_assignment_id IS NULL OR (previous_assignment_id <> id AND version > 1)
    ),
    CONSTRAINT employee_salary_assignments_closed_chk CHECK (
        (effective_to IS NULL) = (closed_at IS NULL) AND (closed_at IS NULL) = (closed_by_user_id IS NULL)
    ),
    CONSTRAINT employee_salary_assignments_voided_chk CHECK (
        (voided_at IS NULL AND voided_by_user_id IS NULL AND void_reason IS NULL)
        OR (voided_at IS NOT NULL AND voided_by_user_id IS NOT NULL AND void_reason IS NOT NULL AND btrim(void_reason) <> '')
    ),
    CONSTRAINT employee_salary_assignments_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT employee_salary_assignments_version_unique UNIQUE (company_id, employee_id, version),
    CONSTRAINT employee_salary_assignments_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT employee_salary_assignments_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT employee_salary_assignments_episode_fkey FOREIGN KEY (company_id, employee_id, employment_episode_id) REFERENCES employment_episodes (company_id, employee_id, id),
    CONSTRAINT employee_salary_assignments_previous_fkey FOREIGN KEY (company_id, previous_assignment_id) REFERENCES employee_salary_assignments (company_id, id),
    CONSTRAINT employee_salary_assignments_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT employee_salary_assignments_closed_by_fkey FOREIGN KEY (closed_by_user_id) REFERENCES users (id),
    CONSTRAINT employee_salary_assignments_voided_by_fkey FOREIGN KEY (voided_by_user_id) REFERENCES users (id),
    CONSTRAINT employee_salary_assignments_no_overlap EXCLUDE USING gist (
        company_id WITH =,
        employee_id WITH =,
        daterange(effective_from, effective_to, '[)') WITH &&
    ) WHERE (voided_at IS NULL)
);

COMMENT ON COLUMN employee_salary_assignments.effective_from IS 'Inclusive first day of this salary version (DQ-1).';
COMMENT ON COLUMN employee_salary_assignments.effective_to IS 'EXCLUSIVE end: the first day this version no longer applies; NULL = open. Show users effective_to - 1 day as "valid until (inclusive)" (DQ-1).';
COMMENT ON COLUMN employee_salary_assignments.line_count IS 'Declared number of lines; immutable. Lines beyond it are refused and exactly this many must exist at commit (Option D).';

CREATE INDEX employee_salary_assignments_lookup_idx ON employee_salary_assignments (company_id, employee_id, effective_from);
CREATE INDEX employee_salary_assignments_episode_idx ON employee_salary_assignments (company_id, employment_episode_id);

CREATE FUNCTION employee_salary_assignments_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    episode record;
    previous record;
    next_version integer;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Salary assignment history cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Salary assignment history cannot be deleted.' USING ERRCODE = 'P0001';
    END IF;

    IF TG_OP = 'INSERT' THEN
        IF NEW.voided_at IS NOT NULL OR NEW.voided_by_user_id IS NOT NULL OR NEW.void_reason IS NOT NULL THEN
            RAISE EXCEPTION 'A new salary assignment cannot be voided.' USING ERRCODE = 'P0001';
        END IF;
        IF NEW.effective_to IS NOT NULL THEN
            RAISE EXCEPTION 'A new salary assignment must be open.' USING ERRCODE = 'P0001';
        END IF;

        SELECT joining_date, last_working_date INTO episode
        FROM employment_episodes
        WHERE company_id = NEW.company_id AND employee_id = NEW.employee_id AND id = NEW.employment_episode_id;
        IF FOUND THEN
            IF NEW.effective_from < episode.joining_date
               OR (episode.last_working_date IS NOT NULL AND NEW.effective_from > episode.last_working_date) THEN
                RAISE EXCEPTION 'A salary assignment must start within its employment episode.' USING ERRCODE = 'P0001';
            END IF;
        END IF;

        SELECT coalesce(max(version), 0) + 1 INTO next_version
        FROM employee_salary_assignments
        WHERE company_id = NEW.company_id AND employee_id = NEW.employee_id;
        IF NEW.version <> next_version THEN
            RAISE EXCEPTION 'A salary assignment must take the next version number for its employee.' USING ERRCODE = 'P0001';
        END IF;

        IF EXISTS (
            SELECT 1 FROM employee_salary_assignments
            WHERE company_id = NEW.company_id AND employee_id = NEW.employee_id
              AND voided_at IS NULL AND effective_from >= NEW.effective_from
        ) THEN
            RAISE EXCEPTION 'A salary assignment cannot start on or before an existing version; arrears are not supported.' USING ERRCODE = 'P0001';
        END IF;

        IF NEW.previous_assignment_id IS NOT NULL THEN
            SELECT employee_id, employment_episode_id, version, voided_at INTO previous
            FROM employee_salary_assignments
            WHERE company_id = NEW.company_id AND id = NEW.previous_assignment_id;
            IF FOUND AND (
                previous.employee_id <> NEW.employee_id
                OR previous.employment_episode_id <> NEW.employment_episode_id
                OR previous.version >= NEW.version
                OR previous.voided_at IS NOT NULL
            ) THEN
                RAISE EXCEPTION 'The previous salary assignment must be an earlier, non-voided version in the same employment episode.' USING ERRCODE = 'P0001';
            END IF;
        END IF;

        NEW.created_at := now();
        RETURN NEW;
    END IF;

    -- UPDATE: exactly one of closing or voiding; nothing else, never reopening or un-voiding.
    IF OLD.voided_at IS NOT NULL THEN
        RAISE EXCEPTION 'A voided salary assignment cannot change.' USING ERRCODE = 'P0001';
    END IF;

    IF OLD.effective_to IS NULL AND NEW.effective_to IS NOT NULL THEN
        IF NEW.closed_at IS NULL OR NEW.closed_by_user_id IS NULL THEN
            RAISE EXCEPTION 'Closing requires effective_to, closed_at and closed_by_user_id together.' USING ERRCODE = 'P0001';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['effective_to', 'closed_at', 'closed_by_user_id'])
           IS DISTINCT FROM
           (to_jsonb(OLD) - ARRAY['effective_to', 'closed_at', 'closed_by_user_id']) THEN
            RAISE EXCEPTION 'Only effective_to, closed_at and closed_by_user_id may change when closing.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;

    IF NEW.voided_at IS NOT NULL THEN
        IF (to_jsonb(NEW) - ARRAY['voided_at', 'voided_by_user_id', 'void_reason'])
           IS DISTINCT FROM
           (to_jsonb(OLD) - ARRAY['voided_at', 'voided_by_user_id', 'void_reason']) THEN
            RAISE EXCEPTION 'Only voided_at, voided_by_user_id and void_reason may change when voiding.' USING ERRCODE = 'P0001';
        END IF;
        IF EXISTS (
            SELECT 1 FROM employee_salary_assignments
            WHERE company_id = OLD.company_id AND employee_id = OLD.employee_id
              AND voided_at IS NULL AND version > OLD.version
        ) THEN
            RAISE EXCEPTION 'Only the latest non-voided salary assignment can be voided.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'A salary assignment can only be closed once or voided; it cannot be reopened or edited.' USING ERRCODE = 'P0001';
END
$$;

CREATE TRIGGER employee_salary_assignments_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON employee_salary_assignments
    FOR EACH ROW EXECUTE FUNCTION employee_salary_assignments_guard();

CREATE TRIGGER employee_salary_assignments_guard_truncate
    BEFORE TRUNCATE ON employee_salary_assignments
    FOR EACH STATEMENT EXECUTE FUNCTION employee_salary_assignments_guard();

-- ---------------------------------------------------------------------------
-- employee_salary_assignment_lines
-- ---------------------------------------------------------------------------
CREATE TABLE employee_salary_assignment_lines (
    id text NOT NULL,
    company_id text NOT NULL,
    salary_assignment_id text NOT NULL,
    pay_component_id text NOT NULL,
    monthly_amount numeric(14, 2) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT employee_salary_assignment_lines_pkey PRIMARY KEY (id),
    CONSTRAINT employee_salary_assignment_lines_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT employee_salary_assignment_lines_amount_chk CHECK (monthly_amount >= 0),
    CONSTRAINT employee_salary_assignment_lines_component_unique UNIQUE (salary_assignment_id, pay_component_id),
    CONSTRAINT employee_salary_assignment_lines_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT employee_salary_assignment_lines_assignment_fkey FOREIGN KEY (company_id, salary_assignment_id) REFERENCES employee_salary_assignments (company_id, id),
    CONSTRAINT employee_salary_assignment_lines_component_fkey FOREIGN KEY (company_id, pay_component_id) REFERENCES pay_components (company_id, id)
);

CREATE INDEX employee_salary_assignment_lines_assignment_idx ON employee_salary_assignment_lines (company_id, salary_assignment_id);
CREATE INDEX employee_salary_assignment_lines_component_idx ON employee_salary_assignment_lines (company_id, pay_component_id);

CREATE FUNCTION employee_salary_assignment_lines_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    declared integer;
    existing integer;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Salary assignment lines cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Salary assignment lines cannot be changed or deleted.' USING ERRCODE = 'P0001';
    END IF;

    -- Option D: lock the parent assignment, then refuse a line beyond its declared count.
    SELECT line_count INTO declared
    FROM employee_salary_assignments
    WHERE company_id = NEW.company_id AND id = NEW.salary_assignment_id
    FOR UPDATE;
    IF NOT FOUND THEN
        -- No visible parent: the composite foreign key reports it (23503).
        RETURN NEW;
    END IF;

    SELECT count(*) INTO existing
    FROM employee_salary_assignment_lines
    WHERE company_id = NEW.company_id AND salary_assignment_id = NEW.salary_assignment_id;
    IF existing >= declared THEN
        RAISE EXCEPTION 'This salary assignment already has its declared number of lines.' USING ERRCODE = 'P0001';
    END IF;

    NEW.created_at := now();
    RETURN NEW;
END
$$;

CREATE TRIGGER employee_salary_assignment_lines_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON employee_salary_assignment_lines
    FOR EACH ROW EXECUTE FUNCTION employee_salary_assignment_lines_guard();

CREATE TRIGGER employee_salary_assignment_lines_guard_truncate
    BEFORE TRUNCATE ON employee_salary_assignment_lines
    FOR EACH STATEMENT EXECUTE FUNCTION employee_salary_assignment_lines_guard();

-- ---------------------------------------------------------------------------
-- Deferred integrity: exactly line_count lines and at least one earning line.
-- ---------------------------------------------------------------------------
CREATE FUNCTION check_salary_assignment_lines() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    line_total integer;
    earning_total integer;
BEGIN
    SELECT count(*), count(*) FILTER (WHERE c.kind = 'earning') INTO line_total, earning_total
    FROM employee_salary_assignment_lines l
    JOIN pay_components c ON c.company_id = l.company_id AND c.id = l.pay_component_id
    WHERE l.company_id = NEW.company_id AND l.salary_assignment_id = NEW.id;
    IF line_total <> NEW.line_count THEN
        RAISE EXCEPTION 'A salary assignment must have exactly its declared number of lines.' USING ERRCODE = '23514';
    END IF;
    IF earning_total < 1 THEN
        RAISE EXCEPTION 'A salary assignment needs at least one earning line.' USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END
$$;

CREATE CONSTRAINT TRIGGER employee_salary_assignments_has_earning
    AFTER INSERT ON employee_salary_assignments
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW
    EXECUTE FUNCTION check_salary_assignment_lines();

-- ---------------------------------------------------------------------------
-- Grant keys: keep the ten existing keys (as replaced by 2026_11_18_120000) and add one.
-- ---------------------------------------------------------------------------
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
    'review_punch_attribution',
    'manage_salary_structure'
));
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Salary structure history is retained evidence. Rollback is not authorized; restore a verified backup or use a reviewed forward migration.');
    }
};
