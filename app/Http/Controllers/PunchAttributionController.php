<?php

namespace App\Http\Controllers;

use App\Attendance\PunchAttributionRegistry;
use App\Http\Requests\DecidePunchAttributionRequest;
use App\Http\Requests\StorePunchAttributionRequest;
use App\Models\Company;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ATT-CALC-UAT-09: overlapping punches (read-only), attribution requests by a
 * punch-recording writer, and independent decisions by a holder of the
 * review_punch_attribution grant. Nothing here recalculates attendance.
 */
class PunchAttributionController extends Controller
{
    public function __construct(private PunchAttributionRegistry $attributions) {}

    public function jsonOverlaps(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json([
            'company_name' => $company->company_name,
            'data' => $this->attributions->overlaps($company->id, $validated['from'], $validated['to']),
        ]);
    }

    public function jsonStore(StorePunchAttributionRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $validated = $request->validated();
        $attribution = $this->attributions->submit($company->id, $validated['punch_event_id'], $validated['selected_work_date'], $validated['reason'], $validated['evidence']);

        return response()->json($this->attributions->row($attribution), 201);
    }

    public function jsonDecide(DecidePunchAttributionRequest $request, CompanyContext $context, string $attribution): JsonResponse
    {
        $company = $this->company($context);
        $decided = $this->attributions->decide($company->id, $attribution, $request->validated('decision'));

        return response()->json($this->attributions->row($decided));
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
