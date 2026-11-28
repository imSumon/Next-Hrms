<?php

namespace App\Payroll;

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
 * PAY-M1b-2A (D6): turns a salary-structure database failure into a safe
 * exception. Only the SQLSTATE and an allow-listed constraint name are used.
 * The original exception, its message, SQL bindings and PostgreSQL DETAIL text
 * are never copied into the result, and the original is not chained as the
 * previous exception, so neither HTTP responses nor ordinary logs can show
 * salary values through this path.
 *
 * PAY-M1b-2A-F1 (D-2A-3): an unexpected failure returns only a generic message
 * with a reference ID; no SQLSTATE or constraint name reaches the client. A
 * restricted diagnostic record (reference, validated SQLSTATE, allow-listed
 * constraint name, nothing else) is written so administrators can match the
 * reference. The original exception object is never logged or reported here.
 */
class SalaryDatabaseErrors
{
    public const UNEXPECTED_MESSAGE = 'The salary structure request could not be completed.';

    public const DIAGNOSTIC_LOG_MESSAGE = 'Salary structure database failure';

    /**
     * Salary-schema constraint names that may appear in restricted diagnostics
     * (in addition to the mapped constraints below). Any other name, including
     * a forged one, is recorded as null.
     */
    private const DIAGNOSTIC_CONSTRAINTS = [
        'pay_component_subcategories_pkey', 'pay_component_subcategories_id_ulid_chk', 'pay_component_subcategories_deactivation_chk',
        'pay_component_subcategories_company_id_id_unique', 'pay_component_subcategories_company_id_id_kind_unique',
        'pay_component_subcategories_company_fkey', 'pay_component_subcategories_created_by_fkey', 'pay_component_subcategories_deactivated_by_fkey',
        'pay_components_pkey', 'pay_components_id_ulid_chk', 'pay_components_deactivation_chk', 'pay_components_company_id_id_unique',
        'pay_components_company_id_id_usage_unique', 'pay_components_company_fkey', 'pay_components_created_by_fkey', 'pay_components_deactivated_by_fkey',
        'employee_salary_assignments_pkey', 'employee_salary_assignments_version_unique', 'employee_salary_assignments_has_earning',
        'employee_salary_assignments_line_count_chk', 'employee_salary_assignments_interval_chk', 'employee_salary_assignments_voided_chk',
        'employee_salary_assignments_closed_chk', 'employee_salary_assignments_previous_chk', 'employee_salary_assignments_employee_fkey',
        'employee_salary_assignments_episode_fkey', 'employee_salary_assignments_previous_fkey',
        'employee_salary_assignment_lines_pkey', 'employee_salary_assignment_lines_amount_chk', 'employee_salary_assignment_lines_usage_chk',
        'employee_salary_assignment_lines_component_unique', 'employee_salary_assignment_lines_assignment_fkey',
        'employee_salary_assignment_lines_component_fkey', 'employee_salary_assignment_lines_component_usage_fkey',
    ];

    /** Constraint name => [field, safe message]. */
    private const CONSTRAINTS = [
        'pay_component_subcategories_company_code_unique' => ['code', 'This subcategory code is already used in this company.'],
        'pay_component_subcategories_code_chk' => ['code', 'The code must start with a capital letter and use only capital letters, digits and underscores (2-30 characters).'],
        'pay_component_subcategories_kind_chk' => ['kind', 'The main category must be earning or deduction.'],
        'pay_component_subcategories_name_chk' => ['name', 'A name is required.'],
        'pay_component_subcategories_display_order_chk' => ['display_order', 'The display order cannot be negative.'],
        'pay_components_company_code_unique' => ['code', 'This salary head code is already used in this company.'],
        'pay_components_code_chk' => ['code', 'The code must start with a capital letter and use only capital letters, digits and underscores (2-30 characters).'],
        'pay_components_name_chk' => ['name', 'A name is required.'],
        'pay_components_display_order_chk' => ['display_order', 'The display order cannot be negative.'],
        'pay_components_kind_chk' => ['purpose', 'The purpose does not match an allowed main category.'],
        'pay_components_purpose_chk' => ['purpose', 'The purpose is not one of the system-defined purposes.'],
        'pay_components_payroll_usage_chk' => ['purpose', 'The purpose does not match an allowed payroll usage.'],
        'pay_components_purpose_mapping_chk' => ['purpose', 'The purpose does not match its main category and payroll usage.'],
        'pay_components_calculation_chk' => ['calculation', 'The calculation must be fixed monthly or prorated by payable days.'],
        'pay_components_deduction_fixed_chk' => ['calculation', 'A deduction must use the fixed monthly calculation.'],
        'pay_components_non_recurring_fixed_chk' => ['calculation', 'This purpose must use the fixed monthly calculation.'],
        'pay_components_subcategory_fkey' => ['subcategory_id', 'The subcategory is not in this company or belongs to a different main category.'],
        // PAY-M1b-2B: employee salary assignments.
        'employee_salary_assignments_no_overlap' => ['effective_from_inclusive', 'This salary assignment overlaps another version for this employee.'],
        'employee_salary_assignments_interval_chk' => ['effective_from_inclusive', 'The effective dates are not valid.'],
        'employee_salary_assignments_reason_chk' => ['reason', 'A reason is required.'],
        'employee_salary_assignments_voided_chk' => ['reason', 'A void reason is required.'],
        'employee_salary_assignments_employee_fkey' => ['employee_id', 'The employee is not in this company.'],
        'employee_salary_assignments_episode_fkey' => ['employment_episode_id', 'The employment episode does not belong to this employee in this company.'],
        'employee_salary_assignment_lines_amount_chk' => ['lines', 'Salary amounts cannot be negative.'],
        'employee_salary_assignment_lines_component_unique' => ['lines', 'Each salary head can appear only once.'],
        'employee_salary_assignment_lines_component_fkey' => ['lines', 'A salary head is not in this company.'],
        'employee_salary_assignment_lines_component_usage_fkey' => ['lines', 'Only recurring salary heads can be used in a salary assignment.'],
    ];

    /** Unique constraints whose violation means a concurrent write took the same slot (409, reload and retry). */
    private const CONFLICT_CONSTRAINTS = ['employee_salary_assignments_version_unique'];

    /** SQLSTATEs that mean "changed at the same time; reload and retry". */
    private const CONFLICTS = ['40001', '40P01', '55P03'];

    /**
     * @param  string|null  $refusal  safe message for a guard-trigger refusal (P0001); the structure message by default
     */
    public function translate(Throwable $error, ?string $refusal = null): Throwable
    {
        $state = $this->sqlState($error);
        $constraint = $this->constraintName($error);

        if ($state === '23505' && $constraint !== null && in_array($constraint, self::CONFLICT_CONSTRAINTS, true)) {
            return new ConflictHttpException('The salary records changed at the same time. Reload and try again.');
        }
        if (in_array($state, ['23505', '23514', '23503', '23P01'], true) && $constraint !== null && isset(self::CONSTRAINTS[$constraint])) {
            [$field, $message] = self::CONSTRAINTS[$constraint];

            return ValidationException::withMessages([$field => $message]);
        }
        if ($state === '22003') {
            return ValidationException::withMessages(['request' => 'A value is outside the allowed range.']);
        }
        if ($state === 'P0001') {
            return ValidationException::withMessages(['request' => $refusal ?? 'This change is not allowed: the record\'s protected fields cannot change, and deactivation cannot be undone.']);
        }
        if (in_array($state, self::CONFLICTS, true)) {
            return new ConflictHttpException('The salary structure changed at the same time. Reload and try again.');
        }

        // Unexpected (D-2A-3): generic client message plus reference; restricted diagnostics only.
        $reference = strtoupper((string) Str::ulid());
        Log::error(self::DIAGNOSTIC_LOG_MESSAGE, $this->diagnostics($reference, $state, $constraint));

        return new RuntimeException(self::UNEXPECTED_MESSAGE.' Reference: '.$reference.'.');
    }

    /**
     * The only fields ever written for an unexpected failure.
     *
     * @return array{reference: string, sqlstate: ?string, constraint: ?string}
     */
    public function diagnostics(string $reference, ?string $state, ?string $constraint): array
    {
        $known = $constraint !== null && (isset(self::CONSTRAINTS[$constraint]) || in_array($constraint, self::DIAGNOSTIC_CONSTRAINTS, true));

        return [
            'reference' => $reference,
            'sqlstate' => $state,
            'constraint' => $known ? $constraint : null,
        ];
    }

    private function sqlState(Throwable $error): ?string
    {
        // PAY-M1b-2B-F1: inside an enclosing transaction Laravel rethrows a deadlock or serialization
        // failure as DeadlockException (no errorInfo, code 0). Read only the SQLSTATE of the original.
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

    /**
     * The constraint name is read only from PostgreSQL's quoted identifier and
     * accepted only if it is a plain lower-case identifier; nothing else from
     * the driver message is used.
     */
    private function constraintName(Throwable $error): ?string
    {
        $text = ($error instanceof QueryException || $error instanceof PDOException) && is_array($error->errorInfo) ? (string) ($error->errorInfo[2] ?? '') : '';
        if (preg_match('/constraint "([a-z0-9_]{1,63})"/', $text, $match) === 1) {
            return $match[1];
        }

        return null;
    }
}
