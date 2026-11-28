<?php

namespace App\Payroll\Policy;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * PAY-M2A-S2: turns a payroll-policy database failure into a safe exception,
 * following SalaryDatabaseErrors (D6, D-2A-3). Only the SQLSTATE and an
 * allow-listed constraint name are read; the driver message, SQL and bindings
 * are never copied, chained, logged or returned.
 */
class PayrollPolicyDatabaseErrors
{
    public const UNEXPECTED_MESSAGE = 'The payroll policy request could not be completed.';

    public const DIAGNOSTIC_LOG_MESSAGE = 'Payroll policy database failure';

    public const CONFLICT_MESSAGE = 'The payroll policy changed at the same time. Reload and try again.';

    /** Constraint name => [field, safe message]. */
    private const CONSTRAINTS = [
        'payroll_policy_versions_published_month_unique' => ['effective_from', 'A published payroll policy already starts in this month.'],
        'payroll_policy_versions_month_start_chk' => ['effective_from', 'The effective date must be the first day of a month.'],
        'payroll_policy_versions_effective_required_chk' => ['effective_from', 'An effective month is required before publishing.'],
        'payroll_policy_versions_basis_chk' => ['calculation_basis', 'The calculation basis must be calendar_days or fixed_30.'],
        'payroll_policy_versions_reason_chk' => ['reason', 'A reason is required.'],
    ];

    /** Unique keys whose violation means a concurrent request took the same slot. */
    private const CONFLICT_CONSTRAINTS = ['payroll_policy_versions_one_draft', 'payroll_policy_versions_company_version_unique'];

    private const DIAGNOSTIC_CONSTRAINTS = [
        'payroll_policy_versions_pkey', 'payroll_policy_versions_id_ulid_chk', 'payroll_policy_versions_version_chk',
        'payroll_policy_versions_revision_chk', 'payroll_policy_versions_state_chk', 'payroll_policy_versions_published_chk',
        'payroll_policy_versions_withdrawn_chk', 'payroll_policy_versions_company_id_id_unique', 'payroll_policy_versions_company_fkey',
        'payroll_policy_versions_created_by_fkey', 'payroll_policy_versions_updated_by_fkey', 'payroll_policy_versions_published_by_fkey',
        'payroll_policy_versions_withdrawn_by_fkey',
    ];

    private const CONCURRENCY_STATES = ['40001', '40P01', '55P03'];

    public function translate(Throwable $error): Throwable
    {
        $state = $this->sqlState($error);
        $constraint = $this->constraintName($error);

        if ($state === '23505' && $constraint !== null && in_array($constraint, self::CONFLICT_CONSTRAINTS, true)) {
            return new ConflictHttpException(self::CONFLICT_MESSAGE);
        }
        if (in_array($state, ['23505', '23514', '23503'], true) && $constraint !== null && isset(self::CONSTRAINTS[$constraint])) {
            [$field, $message] = self::CONSTRAINTS[$constraint];

            return ValidationException::withMessages([$field => $message]);
        }
        if ($state === 'P0001') {
            return ValidationException::withMessages(['request' => 'This payroll policy change is not allowed: published configuration cannot change, policy history is never deleted, and a policy that may already be used by a calculated payroll cannot be published over or withdrawn.']);
        }
        if (in_array($state, self::CONCURRENCY_STATES, true)) {
            return new ConflictHttpException(self::CONFLICT_MESSAGE);
        }

        $reference = strtoupper((string) Str::ulid());
        Log::error(self::DIAGNOSTIC_LOG_MESSAGE, $this->diagnostics($reference, $state, $constraint));

        return new RuntimeException(self::UNEXPECTED_MESSAGE.' Reference: '.$reference.'.');
    }

    /**
     * @return array{reference: string, sqlstate: ?string, constraint: ?string}
     */
    public function diagnostics(string $reference, ?string $state, ?string $constraint): array
    {
        $known = $constraint !== null && (isset(self::CONSTRAINTS[$constraint]) || in_array($constraint, self::CONFLICT_CONSTRAINTS, true) || in_array($constraint, self::DIAGNOSTIC_CONSTRAINTS, true));

        return ['reference' => $reference, 'sqlstate' => $state, 'constraint' => $known ? $constraint : null];
    }

    private function sqlState(Throwable $error): ?string
    {
        if ($error instanceof DeadlockException && $error->getPrevious() !== null) {
            return $this->sqlState($error->getPrevious());
        }
        if ($error instanceof QueryException || $error instanceof PDOException) {
            $state = is_array($error->errorInfo) ? ($error->errorInfo[0] ?? null) : null;
            if (is_string($state) && preg_match('/^[0-9A-Z]{5}$/', $state) === 1) {
                return $state;
            }
            $code = (string) $error->getCode();

            return preg_match('/^[0-9A-Z]{5}$/', $code) === 1 ? $code : null;
        }

        return null;
    }

    private function constraintName(Throwable $error): ?string
    {
        $text = ($error instanceof QueryException || $error instanceof PDOException) && is_array($error->errorInfo) ? (string) ($error->errorInfo[2] ?? '') : '';
        if (preg_match('/constraint "([a-z0-9_]{1,63})"/', $text, $match) === 1) {
            return $match[1];
        }

        return null;
    }
}
