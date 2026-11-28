<?php

namespace App\Http\Controllers;

use App\Employees\InitialDepartmentApprovalRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Step 19B M4-B4C: an authenticated approver records or revokes an HR approval
 * of the exact initial-department decision file. The approver is the session
 * user; the company is the session company context.
 */
class InitialDepartmentApprovalController extends Controller
{
    public function __construct(private InitialDepartmentApprovalRegistry $approvals) {}

    /**
     * M4-B4H-05B: the selected company's approvals and their derived status.
     */
    public function jsonIndex(CompanyContext $context): JsonResponse
    {
        return response()->json(['company_id' => $context->companyId, 'data' => $this->approvals->list($context->companyId)]);
    }

    /**
     * M4-B4H-05B: read-only preview of the exact decision-file text. A plan with
     * conflicts is a 422 that still carries the preview so the rows can be shown.
     */
    public function jsonPreview(Request $request, CompanyContext $context): JsonResponse
    {
        $validated = $request->validate(self::ARTIFACT_RULES);
        try {
            $preview = $this->approvals->preview($context->companyId, $validated['artifact']);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['artifact' => [$exception->getMessage()]]], 422);
        }
        if (! $preview['approvable']) {
            $message = InitialDepartmentApprovalRegistry::CONFLICT_MESSAGE;

            return response()->json(['message' => $message, 'errors' => ['artifact' => [$message]], 'preview' => $preview], 422);
        }

        return response()->json($preview);
    }

    private const ARTIFACT_RULES = [
        'artifact' => ['required', 'string', 'max:200000'],
        'approved_by' => ['prohibited'],
        'approver_user_id' => ['prohibited'],
        'company_id' => ['prohibited'],
    ];

    public function jsonStore(Request $request, CompanyContext $context): JsonResponse
    {
        $validated = $request->validate(self::ARTIFACT_RULES + ['expires_at' => ['nullable', 'date']]);
        try {
            $approval = $this->approvals->approve($context->companyId, $validated['artifact'], $validated['expires_at'] ?? null);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['artifact' => [$exception->getMessage()]]], 422);
        }

        return response()->json($approval, 201);
    }

    public function jsonRevoke(Request $request, CompanyContext $context, string $approval): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000', 'regex:/\S/u']]);
        try {
            $this->approvals->revoke($context->companyId, $approval, $validated['reason']);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['approval' => [$exception->getMessage()]]], 422);
        }

        return response()->json(['approval_id' => $approval, 'revoked' => true]);
    }
}
