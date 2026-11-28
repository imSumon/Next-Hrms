<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceSetupRegistry;
use App\Attendance\PunchWindowDefaultRegistry;
use App\Attendance\PunchWindowPreview;
use App\Http\Requests\AssignDefaultShiftRequest;
use App\Http\Requests\PreviewPunchWindowRequest;
use App\Http\Requests\SaveAttendancePolicyRequest;
use App\Http\Requests\SaveCombinedLeaveStatusCodeRequest;
use App\Http\Requests\SaveLeaveStatusCodeRequest;
use App\Http\Requests\SaveScheduleRuleRequest;
use App\Http\Requests\StoreShiftRequest;
use App\Http\Requests\StorePunchWindowDefaultRequest;
use App\Http\Requests\StoreShiftVersionRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;

class AttendanceSetupController extends Controller
{
    public function __construct(private AttendanceSetupRegistry $setup, private PunchWindowDefaultRegistry $punchWindows) {}

    public function jsonShow(CompanyContext $context): JsonResponse
    {
        return $this->snapshot($this->company($context));
    }

    public function jsonSavePolicy(SaveAttendancePolicyRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $this->setup->savePolicy($company->id, $request->validated());

        return $this->snapshot($company);
    }

    public function jsonStoreShift(StoreShiftRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $this->setup->createShift($company->id, $request->validated('name'));

        return $this->snapshot($company, 201);
    }

    public function jsonStoreShiftVersion(StoreShiftVersionRequest $request, CompanyContext $context, string $shift): JsonResponse
    {
        $company = $this->company($context);
        abort_unless(Shift::query()->where('company_id', $company->id)->where('id', $shift)->exists(), 404);
        $this->setup->addShiftVersion($company->id, $shift, [
            'start_time' => $request->validated('start_time'),
            'end_time' => $request->validated('end_time'),
            'crosses_midnight' => $request->boolean('crosses_midnight'),
            'effective_from' => $request->validated('effective_from'),
            'effective_to' => $request->validated('effective_to'),
            'punch_before_start_minutes' => $request->validated('punch_before_start_minutes'),
            'punch_after_end_minutes' => $request->validated('punch_after_end_minutes'),
            'half_split_minutes' => $request->validated('half_split_minutes'),
        ]);

        return $this->snapshot($company, 201);
    }

    public function jsonStorePunchWindowDefault(StorePunchWindowDefaultRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $added = $this->punchWindows->add($company->id, [
            'opens_at' => (string) $request->validated('opens_at'),
            'closes_at' => (string) $request->validated('closes_at'),
            'closes_next_day' => $request->boolean('closes_next_day'),
            'effective_from' => (string) $request->validated('effective_from'),
            'effective_to' => $request->validated('effective_to'),
        ], $request->boolean('confirm_impact'));

        return response()->json(['company_name' => $company->company_name, 'punch_window_default' => $added['default'], 'impact' => $added['impact'], 'warnings' => $added['warnings']] + $this->setup->snapshot($company->id), 201);
    }

    public function jsonPreviewPunchWindow(PreviewPunchWindowRequest $request, CompanyContext $context, PunchWindowPreview $preview): JsonResponse
    {
        $company = $this->company($context);
        if ($request->filled('shift_id')) {
            abort_unless(Shift::query()->where('company_id', $company->id)->where('id', $request->validated('shift_id'))->exists(), 404);
        }

        return response()->json($preview->preview($company->id, $request->validated()));
    }

    public function jsonSaveCombinedLeaveStatusCode(SaveCombinedLeaveStatusCodeRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $this->setup->saveCombinedLeaveStatusCode($company->id, (string) $request->validated('combined_leave_status_code'));

        return $this->snapshot($company);
    }

    public function jsonSaveLeaveStatusCode(SaveLeaveStatusCodeRequest $request, CompanyContext $context, string $leaveType): JsonResponse
    {
        $company = $this->company($context);
        abort_unless(LeaveType::query()->where('company_id', $company->id)->whereKey($leaveType)->exists(), 404);
        $this->setup->saveLeaveStatusCode($company->id, $leaveType, (string) $request->validated('full_day_status_code'), $request->validated('half_day_status_code'));

        return $this->snapshot($company);
    }

    public function jsonSaveScheduleRule(SaveScheduleRuleRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $this->setup->saveScheduleRule($company->id, $request->validated('shift_winner'), $request->boolean('employee_future_roster_visible'), $request->boolean('confirm_impact'));

        return $this->snapshot($company);
    }

    public function jsonAssignDefaultShift(AssignDefaultShiftRequest $request, CompanyContext $context, string $employee): JsonResponse
    {
        $company = $this->company($context);
        abort_unless(Employee::query()->where('company_id', $company->id)->where('id', $employee)->exists(), 404);
        $this->setup->assignDefaultShift($company->id, $employee, $request->validated('shift_id'));

        return $this->snapshot($company);
    }

    private function snapshot(Company $company, int $status = 200): JsonResponse
    {
        return response()->json(['company_name' => $company->company_name] + $this->setup->snapshot($company->id), $status);
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
