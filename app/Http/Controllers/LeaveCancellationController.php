<?php

namespace App\Http\Controllers;

use App\Leave\LeaveCancellationRegistry;
use App\Leave\LeaveRequestRegistry;
use App\Models\Company;
use App\Models\LeaveCancellationRequest;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveCancellationController extends Controller
{
    public function __construct(private LeaveCancellationRegistry $cancellations, private LeaveRequestRegistry $requests) {}

    public function jsonRequest(Request $request, CompanyContext $context, string $leaveRequest): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000', 'regex:/\S/u']]);
        $cancellation = $this->cancellations->request($company->id, $leaveRequest, $validated['reason']);
        $leave = $this->requests->find($company->id, $cancellation->leave_request_id);

        return response()->json($this->requests->detail($leave) + ['attendance_impact_preview' => $this->cancellations->impact($leave)], 201);
    }

    public function jsonWithdraw(Request $request, CompanyContext $context, string $cancellation): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate(['note' => ['required', 'string', 'max:1000', 'regex:/\S/u']]);
        $withdrawn = $this->cancellations->withdraw($company->id, $cancellation, $validated['note']);

        return response()->json($this->requests->detail($this->requests->find($company->id, $withdrawn->leave_request_id)));
    }

    public function jsonQueue(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate(['state' => ['nullable', 'string', 'in:pending,approved,rejected,withdrawn']]);

        return response()->json([
            'company_name' => $company->company_name,
            'data' => $this->cancellations->queue($company->id, $validated['state'] ?? LeaveCancellationRequest::PENDING)
                ->map(fn (LeaveCancellationRequest $cancellation): array => [
                    'id' => $cancellation->id,
                    'state' => $cancellation->state,
                    'request_channel' => $cancellation->request_channel,
                    'reason' => $cancellation->reason,
                    'requested_by_user_id' => $cancellation->requested_by_user_id,
                    'requested_at' => $cancellation->requested_at?->toIso8601String(),
                    'closed_at' => $cancellation->closed_at?->toIso8601String(),
                    'attendance_impact_state' => $cancellation->attendance_impact_state,
                    'leave' => $this->requests->snapshot($cancellation->leaveRequest),
                    'attendance_impact_preview' => $cancellation->state === LeaveCancellationRequest::PENDING ? $this->cancellations->impact($cancellation->leaveRequest) : $cancellation->attendance_impact,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function jsonDecide(Request $request, CompanyContext $context, string $cancellation): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'note' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
        ]);
        $decided = $this->cancellations->decide($company->id, $cancellation, $validated['decision'], $validated['note']);

        return response()->json($this->requests->detail($this->requests->find($company->id, $decided->leave_request_id)));
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
