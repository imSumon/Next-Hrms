<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PAY-M1b-1: three-level salary-head hierarchy (source only at this gate).
 *
 * Design: docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md section 18 (D1-D6, J3).
 *
 * Main Category -> Subcategory -> Salary Head
 * - Main category is the existing pay_components.kind (earning, deduction). Its
 *   CHECK is unchanged (D1).
 * - pay_component_subcategories: company-defined display grouping with a kind.
 *   Code and kind never change; deactivation is one-way; no delete or truncate.
 *   A subcategory's name does not decide whether a head can be paid (D2).
 * - pay_components gains subcategory_id, purpose and payroll_usage. A CHECK ties
 *   each system-defined purpose to exactly one kind and one payroll_usage, so
 *   payroll_usage cannot be chosen independently of the purpose (J3). The
 *   existing guard already freezes every column outside its allow-list, so the
 *   three new columns can never change after creation.
 * - employee_salary_assignment_lines gains payroll_usage, fixed to
 *   'recurring_salary', and a composite foreign key to pay_components
 *   (company_id, id, payroll_usage). Bonus, overtime, loan-recovery and
 *   statutory heads therefore cannot be monthly salary lines (D4, D5).
 *
 * No PAY-M1a trigger function, CHECK, exclusion or foreign key is changed.
 * Precondition: the three PAY-M1a salary tables must be empty. Existing salary
 * data needs a separate, approved data-migration gate; nothing is deleted,
 * overwritten or backfilled here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

LOCK TABLE pay_components, employee_salary_assignments, employee_salary_assignment_lines IN ACCESS EXCLUSIVE MODE;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist') THEN
        RAISE EXCEPTION 'PAY-M1b-1 requires the btree_gist extension (installed by migration 2026_11_14_150000_enable_btree_gist_extension). It was not created here.';
    END IF;
    IF EXISTS (SELECT 1 FROM pay_components)
       OR EXISTS (SELECT 1 FROM employee_salary_assignments)
       OR EXISTS (SELECT 1 FROM employee_salary_assignment_lines) THEN
        RAISE EXCEPTION 'PAY-M1b-1 requires pay_components, employee_salary_assignments and employee_salary_assignment_lines to be empty. Existing salary data needs a separate, approved data-migration gate; nothing was changed.'
            USING ERRCODE = 'P0001';
    END IF;
END
$$;

-- ---------------------------------------------------------------------------
-- pay_component_subcategories (Level 2)
-- ---------------------------------------------------------------------------
CREATE TABLE pay_component_subcategories (
    id text NOT NULL,
    company_id text NOT NULL,
    kind text NOT NULL,
    code text NOT NULL,
    name text NOT NULL,
    display_order integer NOT NULL DEFAULT 0,
    active boolean NOT NULL DEFAULT true,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    deactivated_by_user_id text NULL,
    deactivated_at timestamptz NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT pay_component_subcategories_pkey PRIMARY KEY (id),
    CONSTRAINT pay_component_subcategories_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT pay_component_subcategories_kind_chk CHECK (kind IN ('earning', 'deduction')),
    CONSTRAINT pay_component_subcategories_code_chk CHECK (code ~ '^[A-Z][A-Z0-9_]{1,29}$'),
    CONSTRAINT pay_component_subcategories_name_chk CHECK (btrim(name) <> ''),
    CONSTRAINT pay_component_subcategories_display_order_chk CHECK (display_order >= 0),
    CONSTRAINT pay_component_subcategories_deactivation_chk CHECK (
        (active AND deactivated_at IS NULL AND deactivated_by_user_id IS NULL)
        OR (NOT active AND deactivated_at IS NOT NULL AND deactivated_by_user_id IS NOT NULL)
    ),
    CONSTRAINT pay_component_subcategories_company_code_unique UNIQUE (company_id, code),
    CONSTRAINT pay_component_subcategories_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT pay_component_subcategories_company_id_id_kind_unique UNIQUE (company_id, id, kind),
    CONSTRAINT pay_component_subcategories_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT pay_component_subcategories_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT pay_component_subcategories_deactivated_by_fkey FOREIGN KEY (deactivated_by_user_id) REFERENCES users (id)
);

CREATE FUNCTION pay_component_subcategories_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Pay component subcategories cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Pay component subcategories cannot be deleted; deactivate them instead.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NOT NEW.active OR NEW.deactivated_at IS NOT NULL OR NEW.deactivated_by_user_id IS NOT NULL THEN
            RAISE EXCEPTION 'A new pay component subcategory must be active.' USING ERRCODE = 'P0001';
        END IF;
        NEW.created_at := now();
        NEW.updated_at := now();
        RETURN NEW;
    END IF;
    IF (to_jsonb(NEW) - ARRAY['name', 'display_order', 'active', 'deactivated_by_user_id', 'deactivated_at', 'updated_at'])
       IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['name', 'display_order', 'active', 'deactivated_by_user_id', 'deactivated_at', 'updated_at']) THEN
        RAISE EXCEPTION 'A pay component subcategory''s company, kind, code and creation details cannot change.' USING ERRCODE = 'P0001';
    END IF;
    IF NOT OLD.active AND (
        NEW.active
        OR NEW.deactivated_at IS DISTINCT FROM OLD.deactivated_at
        OR NEW.deactivated_by_user_id IS DISTINCT FROM OLD.deactivated_by_user_id
    ) THEN
        RAISE EXCEPTION 'A deactivated pay component subcategory cannot be reactivated or have its deactivation changed.' USING ERRCODE = 'P0001';
    END IF;
    NEW.updated_at := now();
    RETURN NEW;
END
$$;

CREATE TRIGGER pay_component_subcategories_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON pay_component_subcategories
    FOR EACH ROW EXECUTE FUNCTION pay_component_subcategories_guard();

CREATE TRIGGER pay_component_subcategories_guard_truncate
    BEFORE TRUNCATE ON pay_component_subcategories
    FOR EACH STATEMENT EXECUTE FUNCTION pay_component_subcategories_guard();

-- ---------------------------------------------------------------------------
-- pay_components (Level 3): subcategory, purpose and payroll usage
-- The table is empty (precondition), so NOT NULL columns need no default.
-- ---------------------------------------------------------------------------
ALTER TABLE pay_components
    ADD COLUMN subcategory_id text NOT NULL,
    ADD COLUMN purpose text NOT NULL,
    ADD COLUMN payroll_usage text NOT NULL;

ALTER TABLE pay_components
    ADD CONSTRAINT pay_components_purpose_chk CHECK (purpose IN (
        'fixed_pay', 'allowance', 'other_earning', 'fixed_deduction',
        'overtime', 'bonus', 'loan_recovery', 'statutory_deduction'
    )),
    ADD CONSTRAINT pay_components_payroll_usage_chk CHECK (payroll_usage IN ('recurring_salary', 'approved_flat_input', 'classification_only')),
    ADD CONSTRAINT pay_components_purpose_mapping_chk CHECK (
        (purpose IN ('fixed_pay', 'allowance', 'other_earning') AND kind = 'earning' AND payroll_usage = 'recurring_salary')
        OR (purpose = 'fixed_deduction' AND kind = 'deduction' AND payroll_usage = 'recurring_salary')
        OR (purpose = 'overtime' AND kind = 'earning' AND payroll_usage = 'approved_flat_input')
        OR (purpose = 'bonus' AND kind = 'earning' AND payroll_usage = 'classification_only')
        OR (purpose IN ('loan_recovery', 'statutory_deduction') AND kind = 'deduction' AND payroll_usage = 'classification_only')
    ),
    ADD CONSTRAINT pay_components_non_recurring_fixed_chk CHECK (payroll_usage = 'recurring_salary' OR calculation = 'fixed_monthly'),
    ADD CONSTRAINT pay_components_company_id_id_usage_unique UNIQUE (company_id, id, payroll_usage),
    ADD CONSTRAINT pay_components_subcategory_fkey FOREIGN KEY (company_id, subcategory_id, kind) REFERENCES pay_component_subcategories (company_id, id, kind);

CREATE INDEX pay_components_subcategory_idx ON pay_components (company_id, subcategory_id);

COMMENT ON COLUMN pay_components.purpose IS 'System-defined purpose (J3). Fixes kind and payroll_usage through pay_components_purpose_mapping_chk; never changes after creation.';
COMMENT ON COLUMN pay_components.payroll_usage IS 'Derived from purpose: recurring_salary (salary lines), approved_flat_input (approved flat inputs such as OT, D5), classification_only (not payable in Phase 1, D4).';

-- ---------------------------------------------------------------------------
-- employee_salary_assignment_lines: only recurring_salary heads
-- Adding a column with a constant default fires no row trigger; the table is empty.
-- ---------------------------------------------------------------------------
ALTER TABLE employee_salary_assignment_lines
    ADD COLUMN payroll_usage text NOT NULL DEFAULT 'recurring_salary';

ALTER TABLE employee_salary_assignment_lines
    ADD CONSTRAINT employee_salary_assignment_lines_usage_chk CHECK (payroll_usage = 'recurring_salary'),
    ADD CONSTRAINT employee_salary_assignment_lines_component_usage_fkey FOREIGN KEY (company_id, pay_component_id, payroll_usage) REFERENCES pay_components (company_id, id, payroll_usage);
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('The salary-head hierarchy is retained structure. Rollback is not authorized; restore a verified backup or use a reviewed forward migration.');
    }
};
