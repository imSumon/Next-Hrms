<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B M3: effective-dated employment facts (approved schema 4.5).
 *
 * One row is one fact over the half-open interval [effective_from,
 * effective_to); an empty effective_to is open. Phase 1 kinds: department,
 * designation, branch, location. Each kind fills exactly its own typed,
 * company-scoped reference column. A location row also carries its branch, and
 * the composite foreign key proves the node belongs to that branch.
 *
 * Overlap: one interval per employee and kind contains a date (exclusion
 * constraint, requires btree_gist from 2026_11_14_150000).
 *
 * Immutability: rows are append-only. The only permitted update closes an
 * open interval once, setting effective_to, closed_at and closed_by_user_id
 * together. Deletes and truncation are refused. Only an approved migration
 * load (source = 'migration') may insert an already-closed interval.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE employment_assignments (
    id text NOT NULL,
    company_id text NOT NULL,
    employee_id text NOT NULL,
    employment_episode_id text NOT NULL,
    fact_kind text NOT NULL,
    department_id text NULL,
    designation_id text NULL,
    branch_id text NULL,
    location_node_id text NULL,
    effective_from date NOT NULL,
    effective_to date NULL,
    source text NOT NULL,
    reason text NOT NULL,
    created_by_user_id text NOT NULL,
    created_at timestamptz NOT NULL,
    closed_by_user_id text NULL,
    closed_at timestamptz NULL,
    CONSTRAINT employment_assignments_pkey PRIMARY KEY (id),
    CONSTRAINT employment_assignments_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT employment_assignments_kind_chk CHECK (fact_kind IN ('department', 'designation', 'branch', 'location')),
    CONSTRAINT employment_assignments_reference_chk CHECK (
        (fact_kind = 'department' AND department_id IS NOT NULL AND designation_id IS NULL AND branch_id IS NULL AND location_node_id IS NULL)
        OR (fact_kind = 'designation' AND designation_id IS NOT NULL AND department_id IS NULL AND branch_id IS NULL AND location_node_id IS NULL)
        OR (fact_kind = 'branch' AND branch_id IS NOT NULL AND department_id IS NULL AND designation_id IS NULL AND location_node_id IS NULL)
        OR (fact_kind = 'location' AND branch_id IS NOT NULL AND location_node_id IS NOT NULL AND department_id IS NULL AND designation_id IS NULL)
    ),
    CONSTRAINT employment_assignments_interval_chk CHECK (effective_to IS NULL OR effective_to > effective_from),
    CONSTRAINT employment_assignments_source_chk CHECK (source IN ('manual', 'legacy_department', 'migration')),
    CONSTRAINT employment_assignments_reason_chk CHECK (btrim(reason) <> ''),
    CONSTRAINT employment_assignments_closed_chk CHECK (
        (effective_to IS NULL) = (closed_at IS NULL) AND (closed_at IS NULL) = (closed_by_user_id IS NULL)
    ),
    CONSTRAINT employment_assignments_company_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT employment_assignments_employee_fkey FOREIGN KEY (company_id, employee_id) REFERENCES employees (company_id, id),
    CONSTRAINT employment_assignments_episode_fkey FOREIGN KEY (company_id, employee_id, employment_episode_id) REFERENCES employment_episodes (company_id, employee_id, id),
    CONSTRAINT employment_assignments_department_fkey FOREIGN KEY (company_id, department_id) REFERENCES departments (company_id, id),
    CONSTRAINT employment_assignments_designation_fkey FOREIGN KEY (company_id, designation_id) REFERENCES designations (company_id, id),
    CONSTRAINT employment_assignments_branch_fkey FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id),
    CONSTRAINT employment_assignments_location_fkey FOREIGN KEY (company_id, branch_id, location_node_id) REFERENCES location_nodes (company_id, branch_id, id),
    CONSTRAINT employment_assignments_created_by_fkey FOREIGN KEY (created_by_user_id) REFERENCES users (id),
    CONSTRAINT employment_assignments_closed_by_fkey FOREIGN KEY (closed_by_user_id) REFERENCES users (id),
    CONSTRAINT employment_assignments_no_overlap EXCLUDE USING gist (
        employee_id WITH =,
        fact_kind WITH =,
        daterange(effective_from, effective_to, '[)') WITH &&
    )
);

CREATE INDEX employment_assignments_lookup_idx ON employment_assignments (company_id, employee_id, fact_kind, effective_from);
CREATE INDEX employment_assignments_episode_idx ON employment_assignments (employment_episode_id);
CREATE INDEX employment_assignments_department_idx ON employment_assignments (company_id, department_id, effective_from) WHERE department_id IS NOT NULL;
CREATE INDEX employment_assignments_designation_idx ON employment_assignments (company_id, designation_id, effective_from) WHERE designation_id IS NOT NULL;
CREATE INDEX employment_assignments_branch_idx ON employment_assignments (company_id, branch_id, effective_from) WHERE branch_id IS NOT NULL;
CREATE INDEX employment_assignments_location_idx ON employment_assignments (company_id, location_node_id, effective_from) WHERE location_node_id IS NOT NULL;

CREATE FUNCTION employment_assignments_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Employment assignment history cannot be truncated.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Employment assignment history cannot be deleted.' USING ERRCODE = 'P0001';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.effective_to IS NOT NULL AND NEW.source <> 'migration' THEN
            RAISE EXCEPTION 'A new employment assignment must be open.' USING ERRCODE = 'P0001';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.effective_to IS NOT NULL THEN
        RAISE EXCEPTION 'A closed employment assignment cannot be changed.' USING ERRCODE = 'P0001';
    END IF;
    IF NEW.effective_to IS NULL OR NEW.closed_at IS NULL OR NEW.closed_by_user_id IS NULL THEN
        RAISE EXCEPTION 'Closing requires effective_to, closed_at and closed_by_user_id together.' USING ERRCODE = 'P0001';
    END IF;
    IF (to_jsonb(NEW) - ARRAY['effective_to', 'closed_at', 'closed_by_user_id'])
       IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['effective_to', 'closed_at', 'closed_by_user_id']) THEN
        RAISE EXCEPTION 'Only effective_to, closed_at and closed_by_user_id may change when closing.' USING ERRCODE = 'P0001';
    END IF;
    RETURN NEW;
END
$$;

CREATE TRIGGER employment_assignments_guard_row
    BEFORE INSERT OR UPDATE OR DELETE ON employment_assignments
    FOR EACH ROW EXECUTE FUNCTION employment_assignments_guard();

CREATE TRIGGER employment_assignments_guard_truncate
    BEFORE TRUNCATE ON employment_assignments
    FOR EACH STATEMENT EXECUTE FUNCTION employment_assignments_guard();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Employment assignment history is retained. Rollback is not authorized.');
    }
};
