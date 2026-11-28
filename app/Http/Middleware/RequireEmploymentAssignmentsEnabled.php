<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Employment assignment endpoints stay hidden (404) until the feature flag
 * attendance.employment_assignments.enabled is turned on. It is off by default.
 */
class RequireEmploymentAssignmentsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('attendance.employment_assignments.enabled') !== true) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
