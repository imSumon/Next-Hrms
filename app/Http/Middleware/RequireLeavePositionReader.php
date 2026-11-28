<?php

namespace App\Http\Middleware;

use App\Leave\LeaveBalanceConfirmerGrant;
use App\Leave\LeavePositionWriterGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read access to leave positions and confirmed balances: the company's
 * leave-position writer or leave balance confirmer.
 */
class RequireLeavePositionReader
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        $user = $request->user();
        $allowed = $user !== null && (
            app(LeavePositionWriterGrant::class)->allows((string) $user->id, $context->companyId)
            || app(LeaveBalanceConfirmerGrant::class)->allows((string) $user->id, $context->companyId)
        );

        if (! $allowed) {
            return response()->json([
                'message' => 'Leave-position records are not authorized.',
            ], 403);
        }

        return $next($request);
    }
}
