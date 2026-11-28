<?php

namespace App\Http\Controllers;

use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Tenancy\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class CompanyContextController extends Controller
{
    public function show(Request $request): View|Response
    {
        $memberships = $this->activeMemberships($request);
        if ($memberships->isEmpty()) {
            return response()->view('employees.unavailable', [], 403);
        }

        return view('auth.company', [
            'memberships' => $memberships,
        ]);
    }

    public function showJson(CompanyContext $context): JsonResponse
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        $policy = AttendancePolicy::query()->where('company_id', $company->id)->first();

        return response()->json([
            'company_id' => $company->id,
            'time_zone' => $policy?->timezone ?? null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = $request->string('company_id')->toString();

        $membership = CompanyMembership::query()
            ->where('user_id', $request->user()->id)
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages([
                'company_id' => 'That company is not an active membership.',
            ]);
        }

        $request->session()->put(CompanyContext::SESSION_KEY, $membership->company_id);

        return redirect()->route('employees.index');
    }

    private function activeMemberships(Request $request): Collection
    {
        return CompanyMembership::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->with('company')
            ->orderBy('id')
            ->get();
    }

    private function selectedCompanyId(Request $request): ?string
    {
        $activeIds = CompanyMembership::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->pluck('company_id');

        $selected = $request->session()->get(CompanyContext::SESSION_KEY);
        if (! is_string($selected) || ! $activeIds->contains($selected)) {
            if ($activeIds->count() === 1) {
                return $activeIds->first();
            }

            return null;
        }

        return $selected;
    }
}
