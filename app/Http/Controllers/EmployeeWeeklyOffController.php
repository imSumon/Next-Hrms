<?php

namespace App\Http\Controllers;

use App\Attendance\EmployeeWeeklyOffRegistry;
use App\Http\Requests\EndEmployeeWeeklyOffRequest;
use App\Http\Requests\StoreEmployeeWeeklyOffRequest;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GAP-P1-WO-01: employee weekly-off assignments in the active company. Routes
 * require the company-scoped manage_attendance_setup grant.
 */
class EmployeeWeeklyOffController extends Controller
{
    public function __construct(private EmployeeWeeklyOffRegistry $weeklyOffs) {}

    public function jsonIndex(Request $request, CompanyContext $context): JsonResponse
    {
        $employeeId = $request->query('employee_id');
        if ($employeeId !== null && (! is_string($employeeId) || preg_match('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/', $employeeId) !== 1)) {
            throw ValidationException::withMessages(['employee_id' => 'The employee id is not valid.']);
        }

        return response()->json(['assignments' => $this->weeklyOffs->history((string) $context->companyId, $employeeId)]);
    }

    public function jsonStore(StoreEmployeeWeeklyOffRequest $request, CompanyContext $context): JsonResponse
    {
        return response()->json($this->weeklyOffs->assign(
            (string) $context->companyId,
            array_values($request->validated('employee_ids')),
            array_map('intval', array_values($request->validated('weekdays') ?? [])),
            $request->validated('effective_from'),
            $request->validated('effective_to'),
            $request->validated('reason'),
            $request->boolean('confirm_impact'),
        ), 201);
    }

    public function jsonEnd(EndEmployeeWeeklyOffRequest $request, CompanyContext $context, string $assignment): JsonResponse
    {
        return response()->json($this->weeklyOffs->end(
            (string) $context->companyId,
            $assignment,
            $request->validated('effective_to'),
            $request->validated('reason'),
            $request->boolean('confirm_impact'),
        ));
    }
}
