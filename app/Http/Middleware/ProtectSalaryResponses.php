<?php

namespace App\Http\Middleware;

use App\Payroll\SalaryRequestExceptions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * PAY-M1c-SEC: closes the controller-path gap of SEC-C for the salary endpoints.
 *
 * Laravel's Route::run() catches an HttpResponseException thrown while the
 * controller runs (including Form Request resolution and registry calls) and
 * returns its embedded response without calling the exception handler, so
 * SalaryRequestExceptions never sees it. Every response the handler renders on
 * the routing pipeline is marked with withException(); a response that comes
 * back here unmarked therefore did not pass through the handler.
 *
 * Registered as the innermost middleware of the salary route group (after
 * authentication, company context and the manage_salary_structure grant), so
 * only the route action's own responses pass through it; 401, 403, 404, 405
 * and 419 responses are produced outside it and are untouched.
 *
 * - 2xx: returned unchanged (normal controller responses).
 * - Handler-rendered (marked) responses: returned unchanged; they are already
 *   safe and keep their validation keys, trusted conflict messages and references.
 * - Unmarked 3xx-5xx: rebuilt by SalaryRequestExceptions::sanitizeEscapedResponse()
 *   (fixed message for 4xx/5xx with validated Allow, Retry-After and rate-limit
 *   headers; generic 500 with a reference and one restricted record for 3xx).
 *
 * Residual limitation: an HttpResponseException carrying a 2xx response cannot
 * be told apart from a normal 2xx response here. Salary controllers, Form
 * Requests and registries must not use HttpResponseException to return
 * successful responses.
 */
class ProtectSalaryResponses
{
    public function __construct(private SalaryRequestExceptions $exceptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return $response;
        }
        if (property_exists($response, 'exception') && $response->exception instanceof Throwable) {
            return $response;
        }

        return $this->exceptions->sanitizeEscapedResponse($response, $request);
    }
}
