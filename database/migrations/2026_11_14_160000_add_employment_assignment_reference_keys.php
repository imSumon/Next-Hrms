<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B M3: composite keys that employment_assignments references.
 *
 * - location_nodes (company_id, id) and (company_id, branch_id, id): a
 *   location fact proves at the database that its node belongs to the
 *   recorded branch of the same company.
 * - employment_episodes (company_id, employee_id, id): an assignment proves
 *   that its episode belongs to the same employee and company.
 *
 * Each key contains the table's primary key, so existing rows always satisfy
 * it. No row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE location_nodes
    ADD CONSTRAINT location_nodes_company_id_id_unique UNIQUE (company_id, id),
    ADD CONSTRAINT location_nodes_company_branch_id_unique UNIQUE (company_id, branch_id, id);

ALTER TABLE employment_episodes
    ADD CONSTRAINT employment_episodes_company_employee_id_unique UNIQUE (company_id, employee_id, id);
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Employment assignment reference keys are retained. Rollback is not authorized.');
    }
};
