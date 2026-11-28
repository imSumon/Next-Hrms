<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Step 19B M2: PostgreSQL prerequisite for effective-dated exclusion
 * constraints (approved TD-12). btree_gist lets a GiST exclusion constraint
 * combine equality on text/ULID columns with daterange overlap.
 *
 * Creates extension objects only (operator classes and support functions).
 * It creates, alters or reads no application table and no row.
 * Idempotent: a database that already has the extension is left unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
    }

    public function down(): void
    {
        throw new RuntimeException('The btree_gist extension is retained. Rollback is not authorized.');
    }
};
