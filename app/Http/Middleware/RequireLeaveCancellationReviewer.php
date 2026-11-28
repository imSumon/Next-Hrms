<?php

namespace App\Http\Middleware;

use App\Leave\LeaveCancellationReviewerGrant;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireLeaveCancellationReviewer
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(CompanyContext::class);
        $user = $request->user();
        if ($user === null || ! app(LeaveCancellationReviewerGrant::class)->allows((string) $user->id, $context->companyId)) {
            return response()->json(['message' => 'Leave cancellation review is not authorized.'], 403);
        }

        return $next($request);
    }
}
