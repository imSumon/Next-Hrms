<?php

namespace App\Http\Middleware;

use App\Leave\LeaveBalanceConfirmerGrant;
use App\Leave\LeavePositionWriterGrant;
use App\Leave\LeaveRequestSubmitterGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read access to the company's leave overview for existing HR leave grants:
 * leave-position writer, leave balance confirmer, or HR-assisted submitter.
 */
class RequireLeaveHrReader
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        $user = $request->user();
        if ($user === null || ! self::allows((string) $user->id, $context->companyId)) {
            return response()->json(['message' => 'The leave overview is not authorized.'], 403);
        }

        return $next($request);
    }

    public static function allows(string $userId, string $companyId): bool
    {
        return app(LeavePositionWriterGrant::class)->allows($userId, $companyId)
            || app(LeaveBalanceConfirmerGrant::class)->allows($userId, $companyId)
            || app(LeaveRequestSubmitterGrant::class)->allows($userId, $companyId);
    }
}
