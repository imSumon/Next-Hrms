<?php

namespace App\Http\Controllers;

use App\Attendance\CompanyCalendarRegistry;
use App\Http\Requests\EndWeeklyOffRuleRequest;
use App\Http\Requests\SaveCalendarDayRequest;
use App\Http\Requests\StoreWeeklyOffRuleRequest;
use App\Models\Company;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CompanyCalendarController extends Controller
{
    public function __construct(private CompanyCalendarRegistry $calendar) {}

    public function jsonShow(Request $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);
        $year = $request->integer('year', (int) Carbon::now()->format('Y'));
        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'The year must be between 2000 and 2100.']);
        }

        return response()->json(['company_name' => $company->company_name] + $this->calendar->snapshot($company->id, $year));
    }

    public function jsonSaveDay(SaveCalendarDayRequest $request, CompanyContext $context, string $date): JsonResponse
    {
        $company = $this->company($context);
        $this->assertDate($date);

        return response()->json($this->calendar->saveDay($company->id, $date, $request->validated('day_kind'), $request->validated('name'), $request->boolean('confirm_impact')));
    }

    public function jsonRemoveDay(Request $request, CompanyContext $context, string $day): JsonResponse
    {
        $company = $this->company($context);

        return response()->json(['removed' => $day, 'impact' => $this->calendar->removeDay($company->id, $day, $request->boolean('confirm_impact'))]);
    }

    public function jsonStoreRule(StoreWeeklyOffRuleRequest $request, CompanyContext $context): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->calendar->addRule($company->id, (int) $request->validated('weekday'), $request->validated('effective_from'), $request->validated('effective_to'), $request->boolean('confirm_impact')), 201);
    }

    public function jsonEndRule(EndWeeklyOffRuleRequest $request, CompanyContext $context, string $rule): JsonResponse
    {
        $company = $this->company($context);

        return response()->json($this->calendar->endRule($company->id, $rule, $request->validated('effective_to'), $request->boolean('confirm_impact')));
    }

    public function jsonRemoveRule(Request $request, CompanyContext $context, string $rule): JsonResponse
    {
        $company = $this->company($context);

        return response()->json(['removed' => $rule, 'impact' => $this->calendar->removeRule($company->id, $rule, $request->boolean('confirm_impact'))]);
    }

    private function assertDate(string $date): void
    {
        $parsed = Carbon::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['calendar_date' => 'The date must be a real calendar date.']);
        }
    }

    private function company(CompanyContext $context): Company
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        return $company;
    }
}
