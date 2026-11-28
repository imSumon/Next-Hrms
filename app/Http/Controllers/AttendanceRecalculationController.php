<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceRecalculation;
use App\Http\Requests\ExecuteAttendanceRecalculationRequest;
use App\Http\Requests\PreviewAttendanceRecalculationRequest;
use App\Models\Company;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;

class AttendanceRecalculationController extends Controller
{
    public function jsonPreview(PreviewAttendanceRecalculationRequest $request, CompanyContext $context, AttendanceRecalculation $recalculation): JsonResponse
    {
        $company = $this->company($context);

        return response()->json(['company_name' => $company->company_name] + $recalculation->preview($company->id, $request->validated('from'), $request->validated('to'), $request->employeeIds()));
    }

    public function jsonExecute(ExecuteAttendanceRecalculationRequest $request, CompanyContext $context, AttendanceRecalculation $recalculation): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($recalculation->execute(
            $company->id,
            $request->validated('from'),
            $request->validated('to'),
            $request->employeeIds(),
            $request->validated('preview_token'),
            trim($request->validated('reason')),
        ));
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
