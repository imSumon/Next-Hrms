<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireCompanyContext;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * PAY-M1c-T2-F1 (D-T2-01): GET /api/company/context must resolve its company through RequireCompanyContext,
 * the only place that binds App\Tenancy\CompanyContext. Database-independent: route registration and the
 * unauthenticated response only.
 */
class CompanyContextRouteTest extends TestCase
{
    public function test_the_company_context_endpoint_runs_inside_require_company_context(): void
    {
        $route = Route::getRoutes()->getByName('api.company.context');

        $this->assertNotNull($route);
        $this->assertSame('api/company/context', $route->uri());
        $this->assertContains('GET', $route->methods());
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth', $middleware);
        $this->assertContains(RequireCompanyContext::class, $middleware);
        $this->assertLessThan(array_search(RequireCompanyContext::class, $middleware, true), array_search('auth', $middleware, true), 'authentication runs before company resolution');
    }

    public function test_the_company_choice_and_switch_routes_stay_outside_require_company_context(): void
    {
        foreach (['company.choose', 'company.switch', 'logout'] as $name) {
            $this->assertNotContains(RequireCompanyContext::class, Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_unauthenticated_requests_are_still_denied(): void
    {
        $this->getJson('/api/company/context')->assertUnauthorized();
    }
}
