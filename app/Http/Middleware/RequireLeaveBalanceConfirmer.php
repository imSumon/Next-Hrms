<?php

namespace App\Http\Middleware;

use App\Leave\LeaveBalanceConfirmerGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLeaveBalanceConfirmer
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        $user = $request->user();
        $allowed = $user !== null && app(LeaveBalanceConfirmerGrant::class)->allows((string) $user->id, $context->companyId);

        if (! $allowed) {
            return response()->json([
                'message' => 'Leave balance confirmation is not authorized.',
            ], 403);
        }

        return $next($request);
    }
}
