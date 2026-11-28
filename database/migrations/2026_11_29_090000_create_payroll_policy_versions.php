<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PAY-M2A-S2: company-wise payroll policy versions and the manage_payroll_policy
 * grant (source only at this gate; execution needs PAY-M2A-T).
 *
 * Design: docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md sections 28.2, 28.4, 28.8.
 *
 * - Exactly two calculation bases: calendar_days (default for new drafts) and
 *   fixed_30 (F5). The only other setting is the optional whole-taka net rounding (U10).
 * - Lifecycle draft -> published -> withdrawn, enforced by a guard trigger:
 *   a new row is always a draft; only a draft is editable; publishing freezes
 *   the configuration; only a published version can be withdrawn (with a
 *   reason); withdrawn versions never change; nothing is ever deleted.
 * - At most one draft per company; at most one published (non-withdrawn)
 *   version per company and effective month, so resolution is never ambiguous.
 * - effective_from is the first day of a calendar month (P9).
 * - Withdrawal is limited to versions whose effective month starts after the
 *   company-local date (payroll_policy_company_today), also for direct writes.
 * - Conservative "used" guard: a version can't be published or withdrawn when a
 *   calculated or finalized payroll run exists for a period starting on or after
 *   its effective month. The run-level policy reference is a PAY-M3 dependency.
 * - (company_id, id) is unique so PAY-M3 can reference a version with a
 *   company-scoped foreign key.
 *
 * The grant CHECK keeps every existing key and adds manage_payroll_policy. No
 * grant row is read or written; grants are still given only through the audited
 * hrms:authorize-attendance-payroll-action command.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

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
    'manage_salary_structure',
    'manage_payroll_policy'
));

CREATE TABLE payroll_policy_versions (
    id text NOT NULL,
    company_id text NOT NULL,
    version_number integer NOT NULL,
    state text NOT NULL DEFAULT 'draft',
    revision integer NOT NULL DEFAULT 1,
    effective_from date NULL,
    calculation_basis text NOT NULL DEFAULT 'calendar_days',
    round_net_to_whole_taka boolean NOT NULL DEFAULT false,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_by_user_id text NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    published_by_user_id text NULL,
    published_at timestamptz NULL,
    withdrawn_by_user_id text NULL,
    withdrawn_at timestamptz NULL,
    withdrawal_reason text NULL,
    CONSTRAINT payroll_policy_versions_pkey PRIMARY KEY (id),
    CONSTRAINT payroll_policy_versions_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT payroll_policy_versions_version_chk CHECK (version_number >= 1),
    CONSTRAINT payroll_policy_versions_revision_chk CHECK (revision >= 1),
    CONSTRAINT payroll_policy_versions_state_chk CHECK (state IN ('draft', 'published', 'withdrawn')),
    CONSTRAINT payroll_policy_versions_basis_chk CHECK (calculation_basis IN ('calendar_days', 'fixed_30')),
    CONSTRAINT payroll_policy_versions_month_start_chk CHECK (effective_from IS NULL OR effective_from = date_trunc('month', effective_from)::date),
    CONSTRAINT payroll_policy_versions_effective_required_chk CHECK (state = 'draft' OR effective_from IS NOT NULL),
    CONSTRAINT payroll_policy_versions_published_chk CHECK (
        (state = 'draft') = (published_by_user_id IS NULL AND published_at IS NULL)
        AND (published_by_user_id IS NULL) = (published_at IS NULL)
    ),
    CONSTRAINT payroll_policy_versions_withdrawn_chk CHECK (
        (state = 'withdrawn') = (withdrawn_by_user_id IS NOT NULL)
        AND (withdrawn_by_user_id IS NULL) = (withdrawn_at IS NULL)
        AND (withdrawn_by_user_id IS NULL) = (withdrawal_reason IS NULL)
    ),
    CONSTRAINT payroll_policy_versions_reason_chk CHECK (withdrawal_reason IS NULL OR btrim(withdrawal_reason) <> ''),
    CONSTRAINT payroll_policy_versions_company_version_unique UNIQUE (company_id, version_number),
    CONSTRAINT payroll_policy_versions_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT payroll_policy_versions_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT payroll_policy_versions_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT payroll_policy_versions_updated_by_fkey FOREIGN KEY (updated_by_user_id) REFERENCES users (id),
    CONSTRAINT payroll_policy_versions_published_by_fkey FOREIGN KEY (published_by_user_id) REFERENCES users (id),
    CONSTRAINT payroll_policy_versions_withdrawn_by_fkey FOREIGN KEY (withdrawn_by_user_id) REFERENCES users (id)
);

COMMENT ON COLUMN payroll_policy_versions.effective_from IS 'First day of the calendar month from which a published version applies; required once published.';
COMMENT ON COLUMN payroll_policy_versions.revision IS 'Optimistic concurrency counter: every update increments it by exactly one.';

CREATE UNIQUE INDEX payroll_policy_versions_one_draft
    ON payroll_policy_versions (company_id)
    WHERE state = 'draft';

CREATE UNIQUE INDEX payroll_policy_versions_published_month_unique
    ON payroll_policy_versions (company_id, effective_from)
    WHERE state = 'published';

CREATE FUNCTION payroll_policy_versions_used(p_company_id text, p_effective_from date) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT EXISTS (
        SELECT 1
        FROM payroll_runs r
        JOIN payroll_periods p ON p.company_id = r.company_id AND p.id = r.payroll_period_id
        WHERE r.company_id = p_company_id
          AND p.period_start >= p_effective_from
          AND (r.calculated_at IS NOT NULL OR r.run_state IN ('draft', 'finalized', 'superseded'))
    );
$$;

-- PAY-M2A-T (R-S2-02, D-S2-05): the company-local date. A company's time zone is its attendance
-- policy time zone. Without one there is no company-local date, so the latest calendar date in
-- use anywhere (UTC+14) is used: withdrawal is then allowed only when the month is in the future
-- everywhere. The server's own time zone is never used. PayrollPolicyRegistry applies the same rule.
CREATE FUNCTION payroll_policy_company_today(p_company_id text) RETURNS date
LANGUAGE sql STABLE AS $$
    SELECT (now() AT TIME ZONE coalesce(
        (SELECT btrim(timezone) FROM attendance_policies WHERE company_id = p_company_id),
        'Etc/GMT-14'
    ))::date;
$$;

CREATE FUNCTION payroll_policy_versions_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Payroll policy versions cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Payroll policy versions cannot be deleted.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'draft' OR NEW.revision <> 1 THEN
            RAISE EXCEPTION 'A new payroll policy version must be a draft at revision 1.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;

    IF NEW.id IS DISTINCT FROM OLD.id
       OR NEW.company_id IS DISTINCT FROM OLD.company_id
       OR NEW.version_number IS DISTINCT FROM OLD.version_number
       OR NEW.created_by_user_id IS DISTINCT FROM OLD.created_by_user_id
       OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
        RAISE EXCEPTION 'A payroll policy version''s identity and creation details cannot change.' USING ERRCODE = 'P0001';
    END IF;
    IF NEW.revision <> OLD.revision + 1 THEN
        RAISE EXCEPTION 'A payroll policy version update must increment its revision by one.' USING ERRCODE = 'P0001';
    END IF;

    IF OLD.state = 'draft' AND NEW.state = 'draft' THEN
        RETURN NEW;
    END IF;

    IF OLD.state = 'draft' AND NEW.state = 'published' THEN
        IF payroll_policy_versions_used(NEW.company_id, NEW.effective_from) THEN
            RAISE EXCEPTION 'A payroll policy cannot start on or before a period that already has a calculated or finalized run.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;

    IF OLD.state = 'published' AND NEW.state = 'withdrawn' THEN
        IF NEW.effective_from IS DISTINCT FROM OLD.effective_from
           OR NEW.calculation_basis IS DISTINCT FROM OLD.calculation_basis
           OR NEW.round_net_to_whole_taka IS DISTINCT FROM OLD.round_net_to_whole_taka
           OR NEW.updated_by_user_id IS DISTINCT FROM OLD.updated_by_user_id
           OR NEW.updated_at IS DISTINCT FROM OLD.updated_at
           OR NEW.published_by_user_id IS DISTINCT FROM OLD.published_by_user_id
           OR NEW.published_at IS DISTINCT FROM OLD.published_at THEN
            RAISE EXCEPTION 'Withdrawing a payroll policy cannot change its configuration.' USING ERRCODE = 'P0001';
        END IF;
        IF NEW.effective_from <= payroll_policy_company_today(NEW.company_id) THEN
            RAISE EXCEPTION 'Only a payroll policy whose effective month has not started can be withdrawn.' USING ERRCODE = 'P0001';
        END IF;
        IF payroll_policy_versions_used(NEW.company_id, NEW.effective_from) THEN
            RAISE EXCEPTION 'A payroll policy that may have been used by a calculated or finalized run cannot be withdrawn.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'A published or withdrawn payroll policy version cannot be changed.' USING ERRCODE = 'P0001';
END;
$$;

CREATE TRIGGER payroll_policy_versions_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON payroll_policy_versions
    FOR EACH ROW EXECUTE FUNCTION payroll_policy_versions_guard();

CREATE TRIGGER payroll_policy_versions_guard_truncate
    BEFORE TRUNCATE ON payroll_policy_versions
    FOR EACH STATEMENT EXECUTE FUNCTION payroll_policy_versions_guard();
SQL);
    }

    public function down(): void
    {
        // R-S2-03: rolling back would delete policy history and invalidate manage_payroll_policy grants,
        // so it is always refused. The exception is raised before anything runs, and the migration stays recorded.
        throw new RuntimeException('Payroll policy versions and the manage_payroll_policy action key are retained. Rollback is not authorized.');
    }
};
