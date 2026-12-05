<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M3-A (D4): the Suspended company status.
 *
 * Only the companies status CHECK changes: Active and withdrawn are kept and
 * Suspended is added. No company row is read, written or changed. A Suspended
 * company is not authorized (CompanyMembership::authorizedFor requires Active),
 * so new and existing company sessions lose its protected resources; all of its
 * data is kept.
 *
 * down() restores the previous CHECK and refuses while any company is Suspended
 * (it never changes a company's status).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceCheck("'Active', 'withdrawn', 'Suspended'");
    }

    public function down(): void
    {
        if ((int) DB::table('companies')->where('status', 'Suspended')->count() > 0) {
            throw new RuntimeException('Suspended companies exist. Reactivate them through the audited platform operation before rolling back; rollback never changes a company status.');
        }
        $this->replaceCheck("'Active', 'withdrawn'");
    }

    private function replaceCheck(string $statuses): void
    {
        DB::unprepared(<<<SQL
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

ALTER TABLE companies DROP CONSTRAINT companies_status_chk;
ALTER TABLE companies ADD CONSTRAINT companies_status_chk CHECK (status IN ({$statuses}));
SQL);
    }
};
