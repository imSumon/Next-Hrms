<?php

namespace App\Http\Controllers;

use App\Employees\EmploymentAssignmentRegistry;
use App\Http\Requests\StoreEmploymentAssignmentRequest;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;

class EmploymentAssignmentController extends Controller
{
    public function __construct(private EmploymentAssignmentRegistry $assignments) {}

    public function jsonIndex(CompanyContext $context, string $employee): JsonResponse
    {
        $this->employee($context, $employee);

        return response()->json([
            'employee_id' => $employee,
            'data' => $this->assignments->history($context->companyId, $employee)
                ->map(fn (EmploymentAssignment $row): array => $this->row($row))
                ->values()
                ->all(),
        ]);
    }

    public function jsonStore(StoreEmploymentAssignmentRequest $request, CompanyContext $context, string $employee): JsonResponse
    {
        $this->employee($context, $employee);
        $result = $this->assignments->record(
            $context->companyId,
            $employee,
            $request->validated('effective_from'),
            $request->validated('reason'),
            $request->changes(),
        );

        return response()->json([
            'employee_id' => $employee,
            'department_id' => $result['department_id'],
            'started' => array_map(fn (EmploymentAssignment $row): array => $this->row($row), $result['started']),
            'ended' => array_map(fn (EmploymentAssignment $row): array => $this->row($row), $result['ended']),
        ], 201);
    }

    private function employee(CompanyContext $context, string $employeeId): Employee
    {
        $employee = Employee::query()->where('company_id', $context->companyId)->where('id', $employeeId)->first();
        abort_if($employee === null, 404);

        return $employee;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(EmploymentAssignment $row): array
    {
        return [
            'id' => $row->id,
            'fact_kind' => $row->fact_kind,
            'employment_episode_id' => $row->employment_episode_id,
            'department_id' => $row->department_id,
            'designation_id' => $row->designation_id,
            'branch_id' => $row->branch_id,
            'location_node_id' => $row->location_node_id,
            'effective_from' => $row->effective_from?->toDateString(),
            'effective_to' => $row->effective_to?->toDateString(),
            'source' => $row->source,
            'reason' => $row->reason,
            'closed_at' => $row->closed_at?->toIso8601String(),
        ];
    }
}
