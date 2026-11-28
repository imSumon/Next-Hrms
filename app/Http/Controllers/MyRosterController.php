<?php

namespace App\Http\Controllers;

use App\Attendance\RosterRegistry;
use App\Models\Company;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class MyRosterController extends Controller
{
    public function __invoke(Request $request, CompanyContext $context, RosterRegistry $roster): JsonResponse
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);
        $month = $request->string('month')->toString();

        return response()->json(['company_name' => $company->company_name] + $roster->myRoster(
            $company->id,
            (string) $request->user()->id,
            $month === '' ? Carbon::now()->format('Y-m') : $month,
        ));
    }
}
