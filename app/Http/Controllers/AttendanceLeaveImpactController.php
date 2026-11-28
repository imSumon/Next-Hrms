<?php

namespace App\Http\Controllers;

use App\Attendance\LeaveImpactRegistry;
use App\Http\Requests\ResolveLeaveImpactRequest;
use App\Models\AttendanceLeaveImpact;
use App\Models\AttendancePayrollActionGrant;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceLeaveImpactController extends Controller
{
    public function __construct(private LeaveImpactRegistry $impacts) {}

    public function jsonIndex(Request $request, CompanyContext $context): JsonResponse
    {
        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));

        return response()->json([
            'impacts' => $this->impacts->pending($context->companyId, $from, $to)
                ->map(fn (AttendanceLeaveImpact $impact): array => $this->impacts->row($impact))
                ->values()
                ->all(),
            'can_resolve_conflicts' => AttendancePayrollActionGrant::query()
                ->where('company_id', $context->companyId)
                ->where('user_id', $request->user()?->getAuthIdentifier())
                ->where('action_key', AttendancePayrollActionGrant::RESOLVE_LEAVE_CONFLICT)
                ->exists(),
        ]);
    }

    public function jsonKeepCorrection(ResolveLeaveImpactRequest $request, CompanyContext $context, string $impact): JsonResponse
    {
        $this->assertCompanyImpact($context, $impact);

        return response()->json(['impact' => $this->impacts->row($this->impacts->keepCorrection($context->companyId, $impact, (string) $request->validated('reason')))]);
    }

    public function jsonSupersedeCorrection(ResolveLeaveImpactRequest $request, CompanyContext $context, string $impact): JsonResponse
    {
        $this->assertCompanyImpact($context, $impact);

        return response()->json(['impact' => $this->impacts->row($this->impacts->supersedeCorrection($context->companyId, $impact, (string) $request->validated('reason')))]);
    }

    private function assertCompanyImpact(CompanyContext $context, string $impact): void
    {
        abort_unless(AttendanceLeaveImpact::query()->where('company_id', $context->companyId)->whereKey($impact)->exists(), 404);
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
