<?php

namespace App\Http\Middleware;

use App\Uat\UatRuntimeGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * PAY-M1c-T1D-1S: runs first on every request, before sessions and business
 * code. With HRMS_UAT_DATABASE_ONLY=1 every request must pass the full UAT
 * guard. Without the flag the request passes unchanged, except that a process
 * configured for the UAT database is refused (fail closed), as is an invalid
 * flag value. The refusal is one fixed 503 body with no detail.
 */
class RequireUatDatabase
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $state = UatRuntimeGuard::flagState();
            if ($state === 'off') {
                return UatRuntimeGuard::configuredForUatDatabase()
                    ? UatRuntimeGuard::refusalResponse()
                    : $next($request);
            }
            if ($state !== 'on') {
                return UatRuntimeGuard::refusalResponse();
            }
            $refusals = app(UatRuntimeGuard::class)->refusals();
        } catch (Throwable) {
            return UatRuntimeGuard::refusalResponse();
        }

        return $refusals === [] ? $next($request) : UatRuntimeGuard::refusalResponse();
    }
}
