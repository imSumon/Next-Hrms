<?php

namespace App\Http\Controllers;

use App\Employees\EmployeeLinkRegistry;
use App\Http\Requests\LinkMemberEmployeeRequest;
use App\Http\Requests\SetEmployeeDepartmentRequest;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;

class EmployeeLinkController extends Controller
{
    public function __construct(private EmployeeLinkRegistry $links) {}

    public function jsonSetDepartment(SetEmployeeDepartmentRequest $request, CompanyContext $context, string $employee): JsonResponse
    {
        $company = $this->company($context);
        abort_unless(Employee::query()->where('company_id', $company->id)->where('id', $employee)->exists(), 404);
        $updated = $this->links->setDepartment($company->id, $employee, $request->validated('department_id'));

        return response()->json(['id' => $updated->id, 'department_id' => $updated->department_id]);
    }

    public function jsonMembers(CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json([
            'data' => CompanyMembership::query()
                ->where('company_id', $company->id)
                ->with(['user', 'employee'])
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyMembership $membership): array => [
                    'id' => $membership->id,
                    'user_name' => $membership->user?->name,
                    'status' => $membership->status,
                    'employee_id' => $membership->employee_id,
                    'employee_code' => $membership->employee?->employee_code,
                ])->values()->all(),
        ]);
    }

    public function jsonLinkMember(LinkMemberEmployeeRequest $request, CompanyContext $context, string $membership): JsonResponse
    {
        $company = $this->company($context);
        abort_unless(CompanyMembership::query()->where('company_id', $company->id)->where('id', $membership)->exists(), 404);
        $updated = $this->links->linkMember($company->id, $membership, $request->validated('employee_id'));

        return response()->json(['id' => $updated->id, 'employee_id' => $updated->employee_id]);
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
