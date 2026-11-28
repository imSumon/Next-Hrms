<?php

namespace App\Http\Controllers;

use App\Attendance\RosterRegistry;
use App\Attendance\ShiftAssignmentRegistry;
use App\Http\Requests\EndShiftAssignmentRequest;
use App\Http\Requests\PublishRosterEntriesRequest;
use App\Http\Requests\ReopenRosterMonthRequest;
use App\Http\Requests\SaveRosterEntriesRequest;
use App\Http\Requests\StoreShiftAssignmentRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Shift;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RosterController extends Controller
{
    public function __construct(private ShiftAssignmentRegistry $assignments, private RosterRegistry $roster) {}

    public function jsonOptions(CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json([
            'company_name' => $company->company_name,
            'shifts' => Shift::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name']),
            'departments' => Department::query()->where('company_id', $company->id)->where('status', 'Active')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function jsonAssignments(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $employeeId = $request->string('employee_id')->toString();

        return response()->json(['data' => $this->assignments->list($company->id, $employeeId === '' ? null : $employeeId)]);
    }

    public function jsonStoreAssignments(StoreShiftAssignmentRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $result = $this->assignments->assign(
            $company->id,
            $request->validated('employee_ids'),
            $request->validated('shift_id'),
            $request->validated('effective_from'),
            $request->validated('effective_to'),
            $request->boolean('confirm_impact'),
        );

        return response()->json($result, $result['assigned'] === [] ? 200 : 201);
    }

    public function jsonEndAssignment(EndShiftAssignmentRequest $request, CompanyContext $context, string $assignment): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->assignments->end($company->id, $assignment, $request->validated('effective_to'), $request->boolean('confirm_impact')));
    }

    public function jsonMonth(Request $request, CompanyContext $context, string $month): JsonResponse
    {
        $company = $this->company($context);
        $departmentId = $request->string('department_id')->toString();

        return response()->json(['company_name' => $company->company_name] + $this->roster->monthly($company->id, $month, $departmentId === '' ? null : $departmentId, $request->integer('page', 1)));
    }

    public function jsonSaveEntries(SaveRosterEntriesRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $result = $this->roster->saveDrafts($company->id, array_values($request->validated('entries')));

        return response()->json($result, $result['saved'] === [] ? 200 : 201);
    }

    public function jsonDiscardEntry(CompanyContext $context, string $entry): JsonResponse
    {
        $company = $this->company($context);
        $this->roster->discard($company->id, $entry);

        return response()->json(['discarded' => $entry]);
    }

    public function jsonPublish(PublishRosterEntriesRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->roster->publish($company->id, $request->validated('entry_ids'), $request->boolean('confirm_impact')));
    }

    public function jsonLockMonth(CompanyContext $context, string $month): JsonResponse
    {
        $company = $this->company($context);
        $row = $this->roster->lockMonth($company->id, $month);

        return response()->json(['month' => $month, 'lock_state' => $row->lock_state]);
    }

    public function jsonReopenMonth(ReopenRosterMonthRequest $request, CompanyContext $context, string $month): JsonResponse
    {
        $company = $this->company($context);
        $row = $this->roster->reopenMonth($company->id, $month, $request->validated('reason'));

        return response()->json(['month' => $month, 'lock_state' => $row->lock_state]);
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
