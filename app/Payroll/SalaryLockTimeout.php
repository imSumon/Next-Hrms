<?php

namespace App\Payroll;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PAY-M1b-2B-F1 (D-2B-6): a five-second, transaction-local lock timeout for
 * salary registry mutations.
 *
 * Call it as the first thing inside the mutation's DB::transaction closure,
 * before any lock is taken. It never changes a server or session setting.
 * - Top level: SET LOCAL ends with the transaction's commit or rollback.
 * - Inside an enclosing transaction (a Laravel savepoint): on success, the
 *   enclosing value is put back with a transaction-local set_config before the
 *   savepoint is released. On failure, nothing runs here (the transaction may
 *   be aborted); rolling back to the savepoint restores the earlier value,
 *   because PostgreSQL undoes SET LOCAL done after a savepoint on rollback to it.
 *
 * A timeout raises 55P03, which SalaryDatabaseErrors turns into a sanitized
 * 409. Nothing is retried.
 */
final class SalaryLockTimeout
{
    public const VALUE = '5s';

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(callable $work): mixed
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The salary lock timeout must be applied inside the mutation transaction.');
        }

        $previous = (string) DB::selectOne("select current_setting('lock_timeout') as value")->value;
        DB::statement("set local lock_timeout = '".self::VALUE."'");

        $result = $work();

        DB::selectOne("select set_config('lock_timeout', ?, true) as value", [$previous]);

        return $result;
    }
}
