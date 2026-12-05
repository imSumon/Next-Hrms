<?php

namespace App\Http\Middleware;

use App\Models\CompanyMembership;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCompanyContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $this->unavailable($request);
        }

        $activeIds = CompanyMembership::authorizedFor((string) $user->id)->pluck('company_id');

        if ($activeIds->isEmpty()) {
            $request->session()->forget(CompanyContext::SESSION_KEY);

            return $this->unavailable($request);
        }

        $selected = $request->session()->get(CompanyContext::SESSION_KEY);
        if (! is_string($selected) || ! $activeIds->contains($selected)) {
            $request->session()->forget(CompanyContext::SESSION_KEY);
            $selected = null;
        }

        // M2 (D-LOCAL-03): no automatic selection, even with a single membership.
        if (! is_string($selected)) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'An active company must be selected.',
                ], 403);
            }

            return redirect()->route('company.choose');
        }

        $membership = CompanyMembership::authorizedFor((string) $user->id)
            ->where('company_id', $selected)
            ->first();

        view()->share('canManageEmployees', (bool) $membership?->can_manage_employees);
        view()->share('navMemberships', CompanyMembership::authorizedFor((string) $user->id)
            ->with('company')
            ->orderBy('id')
            ->get());

        app()->instance(CompanyContext::class, new CompanyContext($selected));

        return $next($request);
    }

    private function unavailable(Request $request): Response
    {
        if ($request->is('api/*')) {
            return response()->json([
                'message' => 'This account has no active company membership.',
            ], 403);
        }

        return response()->view('employees.unavailable', [], 403);
    }
}
