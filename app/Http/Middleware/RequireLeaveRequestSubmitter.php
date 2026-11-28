<?php

namespace App\Http\Middleware;

use App\Leave\LeaveRequestSubmitterGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLeaveRequestSubmitter
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        $user = $request->user();
        if ($user === null || ! app(LeaveRequestSubmitterGrant::class)->allows((string) $user->id, $context->companyId)) {
            return response()->json(['message' => 'HR-assisted leave submission is not authorized.'], 403);
        }

        return $next($request);
    }
}
