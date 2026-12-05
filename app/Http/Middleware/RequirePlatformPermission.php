<?php

namespace App\Http\Middleware;

use App\Platform\PlatformAuthority;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * M3-A: guards platform routes (usage: RequirePlatformPermission::class.':platform.companies.view').
 * M3-C: 'a|b' accepts any one of the listed keys; the service still checks the exact key.
 * Checked on every request, so deactivation or revocation applies to existing sessions.
 * It never binds or implies a company context and is never used on company routes.
 */
class RequirePlatformPermission
{
    public function __construct(private PlatformAuthority $platform) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $allowed = array_filter(explode('|', $permission), fn (string $key): bool => $this->platform->can($user, $key));
        if ($allowed === []) {
            return response()->json(['message' => 'This platform action is not authorized for this account.'], 403);
        }

        return $next($request);
    }
}
