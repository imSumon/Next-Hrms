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
            // M3-B: a platform administrator without company access returns to the platform workspace.
            if (app(\App\Platform\PlatformAuthority::class)->administrator($request->user()) !== null) {
                return redirect()->to(LoginController::PLATFORM_HOME);
            }

            return response()->view('employees.unavailable', [], 403);
        }

        // M2 (D-LOCAL-03): the current selection is shown only while it is still authorized.
        $selected = $request->session()->get(CompanyContext::SESSION_KEY);

        return view('auth.company', [
            'memberships' => $memberships,
            'selectedCompanyId' => is_string($selected) && $memberships->contains('company_id', $selected) ? $selected : null,
        ]);
    }

    public function showJson(Request $request, CompanyContext $context): JsonResponse
    {
        $company = Company::query()->find($context->companyId);
        abort_if($company === null, 404);

        $policy = AttendancePolicy::query()->where('company_id', $company->id)->first();

        return response()->json([
            'company_id' => $company->id,
            // UX-NAV-01B: the shell reads the active company's name here, not from the employee directory.
            'company_name' => $company->company_name,
            'time_zone' => $policy?->timezone ?? null,
            // M2: the shell offers "Switch company" only when another authorized company exists.
            'can_switch_company' => CompanyMembership::authorizedFor((string) $request->user()->id)->count() > 1,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = $request->string('company_id')->toString();

        // M2 (D-LOCAL-03): only an active membership in an active company can be selected.
        $membership = CompanyMembership::authorizedFor((string) $request->user()->id)
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages([
                'company_id' => 'That company is not available to this account.',
            ]);
        }

        $request->session()->put(CompanyContext::SESSION_KEY, $membership->company_id);

        // The React landing page opens the member's permission-based workspace.
        return redirect()->to(LoginController::APPLICATION_HOME);
    }

    private function activeMemberships(Request $request): Collection
    {
        return CompanyMembership::authorizedFor((string) $request->user()->id)
            ->with('company')
            ->get()
            ->sortBy(fn (CompanyMembership $membership): string => mb_strtolower((string) $membership->company?->company_name))
            ->values();
    }
}
