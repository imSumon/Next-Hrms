<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M3-C (D1): the Pending company status for newly onboarded companies.
 *
 * Only the companies status CHECK changes: Active, withdrawn and Suspended are kept and
 * Pending is added. No company row is read, written or changed. A Pending company is not
 * authorized (CompanyMembership::authorizedFor requires Active), so no company operation
 * is possible until an authorized, audited activation.
 *
 * down() restores the M3-A CHECK and refuses while any company is Pending
 * (it never changes a company's status).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceCheck("'Pending', 'Active', 'Suspended', 'withdrawn'");
    }

    public function down(): void
    {
        if ((int) DB::table('companies')->where('status', 'Pending')->count() > 0) {
            throw new RuntimeException('Pending companies exist. Activate them through the audited platform operation before rolling back; rollback never changes a company status.');
        }
        $this->replaceCheck("'Active', 'withdrawn', 'Suspended'");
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
