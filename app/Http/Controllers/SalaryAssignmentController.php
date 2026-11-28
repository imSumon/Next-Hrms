<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReactivateSalaryAssignmentRequest;
use App\Http\Requests\SalaryAssignmentHistoryRequest;
use App\Http\Requests\SalaryAssignmentStatusRequest;
use App\Http\Requests\SalaryAssignmentValidityRequest;
use App\Http\Requests\StoreSalaryAssignmentRequest;
use App\Http\Requests\VoidSalaryAssignmentRequest;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmployeeSalaryAssignmentLine;
use App\Payroll\SalaryAssignmentRegistry;
use App\Payroll\SalaryAssignmentStatusReport;
use App\Tenancy\CompanyContext;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * PAY-M1b-2C: employee salary assignment history, validity lookup, assignment,
 * void and explicit reactivation for the active company. Routes require auth,
 * RequireCompanyContext and the manage_salary_structure grant.
 *
 * Each write is exactly one SalaryAssignmentRegistry call. The registry owns
 * the transaction, the lock timeout, the employee and version locks, the audit
 * and the safe translation of database failures (sanitized 422 or 409). No
 * controller transaction is opened and no exception is caught here, so a
 * failed (aborted) transaction is never used again.
 *
 * Responses list fields explicitly (no model serialization). Amounts are the
 * stored numeric(14,2) values as strings with two decimals. Dates use the
 * inclusive names from DQ-1; the raw exclusive end date is never returned.
 */
class SalaryAssignmentController extends Controller
{
    public function __construct(private SalaryAssignmentRegistry $registry) {}

    public function jsonHistory(SalaryAssignmentHistoryRequest $request, CompanyContext $context): JsonResponse
    {
        $employeeId = $this->employeeInCompany($context, (string) $request->payload()['employee_id']);
        $versions = $this->registry->history($context->companyId, $employeeId);
        $latest = $versions->sortBy('version')->last();

        // D-C03B: the client sends these two values back as expected_latest_version and expected_latest_state.
        return response()->json([
            'employee_id' => $employeeId,
            'latest_version' => $latest instanceof EmployeeSalaryAssignment ? (int) $latest->version : null,
            'latest_state' => $latest instanceof EmployeeSalaryAssignment ? SalaryAssignmentRegistry::stateOf($latest) : null,
            'data' => $versions->map(fn (EmployeeSalaryAssignment $assignment): array => $this->row($assignment))->values()->all(),
        ]);
    }

    /**
     * D-2B-4: salary assignment validity only. It does not establish employment
     * or payroll eligibility; payroll must check the version's employment
     * episode dates separately.
     */
    public function jsonValidOn(SalaryAssignmentValidityRequest $request, CompanyContext $context): JsonResponse
    {
        $payload = $request->payload();
        $employeeId = $this->employeeInCompany($context, (string) $payload['employee_id']);
        $assignment = $this->registry->activeOn($context->companyId, $employeeId, (string) $payload['date']);

        return response()->json([
            'employee_id' => $employeeId,
            'date' => (string) $payload['date'],
            'meaning' => 'assignment_validity_only',
            'employment_or_payroll_eligibility_checked' => false,
            'assignment' => $assignment instanceof EmployeeSalaryAssignment ? $this->row($assignment) : null,
        ]);
    }

    /**
     * PAY-M1c-3B: company-wide Salary Assignment Status (read-only, server-paged).
     * The report returns an explicit allowlisted structure without salary amounts,
     * lines, reasons or audit data.
     */
    public function jsonStatus(SalaryAssignmentStatusRequest $request, CompanyContext $context, SalaryAssignmentStatusReport $report): JsonResponse
    {
        return response()->json($report->run($context->companyId, $request->payload()));
    }

    public function jsonStore(StoreSalaryAssignmentRequest $request, CompanyContext $context): JsonResponse
    {
        $assignment = $this->registry->assign($context->companyId, (string) $request->payload()['employee_id'], $request->payload(['employee_id']));

        return response()->json($this->row($assignment), 201);
    }

    public function jsonReactivate(ReactivateSalaryAssignmentRequest $request, CompanyContext $context): JsonResponse
    {
        $assignment = $this->registry->reactivate($context->companyId, (string) $request->payload()['employee_id'], $request->payload(['employee_id']));

        return response()->json($this->row($assignment), 201);
    }

    public function jsonVoid(VoidSalaryAssignmentRequest $request, CompanyContext $context, string $assignment): JsonResponse
    {
        $voided = $this->registry->void($context->companyId, $assignment, $request->payload());

        return response()->json($this->row($voided));
    }

    /**
     * Reads return a field error, not an empty list, for an employee outside the
     * active company (writes are checked by the registry under its lock).
     */
    private function employeeInCompany(CompanyContext $context, string $employeeId): string
    {
        $exists = Employee::query()->where('company_id', $context->companyId)->where('id', $employeeId)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['employee_id' => 'The employee is not in this company.']);
        }

        return $employeeId;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(EmployeeSalaryAssignment $assignment): array
    {
        $state = SalaryAssignmentRegistry::stateOf($assignment);

        return [
            'id' => $assignment->id,
            'employee_id' => $assignment->employee_id,
            'employment_episode_id' => $assignment->employment_episode_id,
            'version' => $assignment->version,
            'previous_assignment_id' => $assignment->previous_assignment_id,
            'state' => $state,
            'effective_from_inclusive' => $assignment->effective_from?->toDateString(),
            'effective_until_inclusive' => $assignment->effectiveUntilInclusive()?->toDateString(),
            'currency' => $assignment->currency,
            'source' => $assignment->source,
            'reason' => $assignment->reason,
            'voided_at' => $assignment->voided_at instanceof DateTimeInterface ? $assignment->voided_at->format(DateTimeInterface::ATOM) : null,
            'void_reason' => $assignment->void_reason,
            'line_count' => $assignment->line_count,
            'lines' => $assignment->lines
                ->sortBy('pay_component_id')
                ->map(fn (EmployeeSalaryAssignmentLine $line): array => [
                    'pay_component_id' => $line->pay_component_id,
                    'monthly_amount' => (string) $line->monthly_amount,
                ])->values()->all(),
        ];
    }
}
