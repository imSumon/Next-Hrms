<?php

namespace App\Payroll\Policy;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PAY-M2A-S2: a per-company, transaction-scoped advisory lock that serializes
 * payroll policy lifecycle actions (exclusive) against each other and against
 * policy resolution inside a payroll transaction (shared). PAY-M3 calculation
 * must resolve the policy inside its transaction so it holds the shared lock
 * until it records the run's policy reference.
 */
final class PayrollPolicyLock
{
    /** Fixed first key of the two-key advisory lock; the second key is hashtext(company_id). */
    public const NAMESPACE_KEY = 280400;

    public static function exclusive(string $companyId): void
    {
        self::assertInTransaction();
        DB::select('select pg_advisory_xact_lock(?, hashtext(?))', [self::NAMESPACE_KEY, $companyId]);
    }

    public static function shared(string $companyId): void
    {
        self::assertInTransaction();
        DB::select('select pg_advisory_xact_lock_shared(?, hashtext(?))', [self::NAMESPACE_KEY, $companyId]);
    }

    private static function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The payroll policy lock must be taken inside a transaction.');
        }
    }
}
