<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireLeaveHrReader;
use App\Http\Requests\DecideLeaveRequest;
use App\Http\Requests\SubmitAssistedLeaveRequest;
use App\Http\Requests\SubmitLeaveRequest;
use App\Http\Requests\WithdrawLeaveRequest;
use App\Leave\LeaveApproverGrant;
use App\Leave\LeaveBalanceConfirmerGrant;
use App\Leave\LeaveBalanceRegistry;
use App\Leave\LeaveCancellationReviewerGrant;
use App\Leave\LeavePositionWriterGrant;
use App\Leave\LeaveRequestRegistry;
use App\Leave\LeaveRequestSubmitterGrant;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    public function __construct(private LeaveRequestRegistry $requests) {}

    public function jsonSubmit(SubmitLeaveRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->requests->detail($this->requests->submit($company->id, $request->validated(), 'self')), 201);
    }

    public function jsonSubmitAssisted(SubmitAssistedLeaveRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->requests->detail($this->requests->submit($company->id, $request->validated(), 'assisted')), 201);
    }

    public function jsonMine(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json([
            'company_name' => $company->company_name,
            'data' => $this->requests->forEmployee($company->id, (string) $request->user()->id)
                ->map(fn (LeaveRequest $leave): array => $this->requests->snapshot($leave))
                ->values()
                ->all(),
        ]);
    }

    public function jsonMyBalance(Request $request, CompanyContext $context, LeaveBalanceRegistry $balances): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate([
            'leave_type_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'on' => ['required', 'date_format:Y-m-d'],
        ]);
        $employeeId = $this->requests->linkedEmployee($company->id, (string) $request->user()->id);
        $balance = $balances->confirmed($company->id, $employeeId, $validated['leave_type_id'], Carbon::createFromFormat('!Y-m-d', $validated['on']));

        return response()->json(['on' => $validated['on'], 'confirmed' => $balance !== null, 'balance' => $balance]);
    }

    /**
     * The signed-in user's own leave grants in the active company, for navigation.
     */
    public function jsonAccess(Request $request, CompanyContext $context, LeaveApproverGrant $approvers): JsonResponse
    {
        $company = $this->company($context);
        $userId = (string) $request->user()->id;
        $employeeId = CompanyMembership::query()->where('company_id', $company->id)->where('user_id', $userId)->where('status', 'active')->value('employee_id');
        $employee = $employeeId === null ? null : Employee::query()->where('company_id', $company->id)->find($employeeId);

        return response()->json([
            'company_name' => $company->company_name,
            'employee' => $employee === null ? null : ['id' => $employee->id, 'employee_code' => $employee->employee_code, 'display_name' => $employee->display_name],
            'writer' => app(LeavePositionWriterGrant::class)->allows($userId, $company->id),
            'confirmer' => app(LeaveBalanceConfirmerGrant::class)->allows($userId, $company->id),
            'submitter' => app(LeaveRequestSubmitterGrant::class)->allows($userId, $company->id),
            'approver_levels' => $approvers->levels($userId, $company->id),
            'cancellation_reviewer' => app(LeaveCancellationReviewerGrant::class)->allows($userId, $company->id),
        ]);
    }

    public function jsonMyBalances(Request $request, CompanyContext $context, LeaveBalanceRegistry $balances): JsonResponse
    {
        $company = $this->company($context);
        $on = $this->onDate($request);
        $employeeId = $this->requests->linkedEmployee($company->id, (string) $request->user()->id);

        return response()->json(['on' => $on->toDateString(), 'data' => $balances->confirmedForEmployee($company->id, $employeeId, $on)]);
    }

    public function jsonEmployeeBalances(Request $request, CompanyContext $context, LeaveBalanceRegistry $balances): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate(['employee_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/']]);
        $on = $this->onDate($request);

        return response()->json(['on' => $on->toDateString(), 'data' => $balances->confirmedForEmployee($company->id, $validated['employee_id'], $on)]);
    }

    public function jsonIndex(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $filters = $request->validate([
            'employee_id' => ['nullable', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'state' => ['nullable', 'string', 'in:pending,approved,rejected,withdrawn'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $page = $this->requests->overview($company->id, $filters);

        return response()->json([
            'company_name' => $company->company_name,
            'data' => collect($page->items())->map(fn (LeaveRequest $leave): array => $this->requests->snapshot($leave))->values()->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function jsonShow(Request $request, CompanyContext $context, LeaveApproverGrant $approvers, string $leaveRequest): JsonResponse
    {
        $company = $this->company($context);
        $leave = $this->requests->find($company->id, $leaveRequest);
        $userId = (string) $request->user()->id;
        $visible = $leave instanceof LeaveRequest && (
            $leave->submitted_by_user_id === $userId
            || $this->requests->linkedUser($company->id, $leave->employee_id) === $userId
            || $approvers->allows($userId, $company->id)
            || RequireLeaveHrReader::allows($userId, $company->id)
            || app(LeaveCancellationReviewerGrant::class)->allows($userId, $company->id)
        );
        abort_unless($visible, 404);

        return response()->json($this->requests->detail($leave));
    }

    public function jsonWithdraw(WithdrawLeaveRequest $request, CompanyContext $context, string $leaveRequest): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->requests->detail($this->requests->withdraw($company->id, $leaveRequest, $request->validated('note'))));
    }

    public function jsonQueue(Request $request, CompanyContext $context, LeaveApproverGrant $approvers): JsonResponse
    {
        $company = $this->company($context);
        $levels = $approvers->levels((string) $request->user()->id, $company->id);
        $level = $request->integer('level');
        if ($level !== 0) {
            if (! in_array($level, $levels, true)) {
                throw ValidationException::withMessages(['level' => 'You hold no leave approver grant for level '.$level.'.']);
            }
            $levels = [$level];
        }

        return response()->json([
            'company_name' => $company->company_name,
            'levels' => $levels,
            'data' => $this->requests->queue($company->id, $levels)
                ->map(fn (LeaveRequest $leave): array => $this->requests->snapshot($leave) + [
                    'pending_level' => $leave->approved_levels + 1,
                    'display_name' => $leave->employee?->display_name,
                    'leave_type_name' => $leave->leaveType?->name,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function jsonDecide(DecideLeaveRequest $request, CompanyContext $context, string $leaveRequest): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->requests->detail($this->requests->decide($company->id, $leaveRequest, $request->validated('decision'), $request->validated('note'))));
    }

    private function onDate(Request $request): Carbon
    {
        $validated = $request->validate(['on' => ['nullable', 'date_format:Y-m-d']]);

        return isset($validated['on']) ? Carbon::createFromFormat('!Y-m-d', $validated['on']) : Carbon::today();
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
