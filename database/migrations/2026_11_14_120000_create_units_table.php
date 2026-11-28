<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B-1: Unit / Operational Unit master under a Branch / Site.
 *
 * Company -> Branch -> Unit. A unit always belongs to exactly one branch of
 * the same company. (company_id, branch_id, id) is unique so later employee
 * organization assignments can prove with a foreign key that a unit belongs
 * to the assigned branch. employment_episodes gains (company_id, id) so those
 * assignments can reference an episode of the same company. Both are additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE units (
    id text NOT NULL,
    company_id text NOT NULL,
    branch_id text NOT NULL,
    code text NULL,
    name text NOT NULL,
    status text NOT NULL,
    source_system text NULL,
    source_key text NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CONSTRAINT units_pkey PRIMARY KEY (id),
    CONSTRAINT units_id_ulid_chk CHECK (id ~ '^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$'),
    CONSTRAINT units_status_chk CHECK (status IN ('Active', 'withdrawn')),
    CONSTRAINT units_company_id_id_unique UNIQUE (company_id, id),
    CONSTRAINT units_company_branch_id_unique UNIQUE (company_id, branch_id, id),
    CONSTRAINT units_company_id_fkey FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT units_company_branch_fkey FOREIGN KEY (company_id, branch_id) REFERENCES branches (company_id, id)
);

CREATE UNIQUE INDEX units_company_code_unique
    ON units (company_id, code)
    WHERE code IS NOT NULL;

ALTER TABLE employment_episodes
    ADD CONSTRAINT employment_episodes_company_id_id_unique UNIQUE (company_id, id);
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Unit schema is retained. Rollback is not authorized.');
    }
};
