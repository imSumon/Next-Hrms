<?php

namespace Tests\Feature;

use App\Attendance\AttendancePayrollActionGrantCheck;
use App\Http\Middleware\ProtectSalaryResponses;
use App\Http\Middleware\RequireAttendancePayrollAction;
use App\Http\Middleware\RequireLocalTestDatabase;
use App\Http\Requests\StoreSalaryAssignmentRequest;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Payroll\SalaryAssignmentRegistry;
use App\Payroll\SalaryDatabaseErrors;
use App\Payroll\SalaryRequestExceptions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\EmployeeDatabaseTestCase;
use Throwable;

/**
 * PAY-M1b-2D and PAY-M1b-2D-F1 (SEC-F1) request-path security for the salary
 * endpoints: unexpected failures in global middleware, route middleware, Form
 * Request resolution, controllers and registries return a generic 500 with a
 * reference and write only the D-2A-3 diagnostic fields, also with APP_DEBUG
 * on and when logging fails; HTTP, authentication and validation errors keep
 * their status and trusted messages without exposing sensitive values; other
 * routes keep Laravel's default behaviour.
 *
 * Failures are injected with synthetic values (987654.32 is a fake amount);
 * no real salary data is used. Logs go to the null channel and are captured
 * from MessageLogged events, so nothing is written to a log file.
 *
 * The 419 case injects a TokenMismatchException to cover how it is rendered.
 * It does not test CSRF enforcement: Laravel skips the CSRF check while
 * running unit tests.
 *
 * NOT VERIFIED: authored at Gates PAY-M1b-2D and PAY-M1b-2D-F1 and not run.
 * They need a separately authorized test gate on proedge_new_hrms_test.
 */
class SalaryRequestSecurityTest extends EmployeeDatabaseTestCase
{
    private const AMOUNT = '987654.32';

    private const ULID = '01KZZZZZZZZZZZZZZZZZZZZZZZ';

    private const GENERIC = '/^The salary structure request could not be completed\. Reference: ([0-9A-Z]{26})\.$/';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true, 'logging.default' => 'null']);
        Log::listen(function (MessageLogged $message): void {
            $this->logged[] = $message;
        });
    }

    public function test_an_unexpected_route_middleware_failure_returns_a_generic_reference_and_restricted_diagnostics(): void
    {
        $this->signedIn();
        $this->failInRouteMiddleware($this->queryException('XX000'));

        $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments?note='.self::AMOUNT, $this->body()));
        $this->assertOnlyDiagnostic(SalaryDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => 'XX000', 'constraint' => null]);
    }

    public function test_a_global_middleware_failure_before_routing_is_protected_only_on_salary_paths(): void
    {
        Route::get('/api/pay-m1b-2d-unrelated', fn () => 'not reached');
        $this->app->instance(RequireLocalTestDatabase::class, new class
        {
            public function handle(mixed $request, mixed $next): never
            {
                throw new RuntimeException('Synthetic pre-routing failure 987654.32 insert into employee_salary_assignment_lines');
            }
        });

        $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));
        $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);

        // An unrelated path keeps the default debug rendering and report.
        $this->logged = [];
        $this->getJson('/api/pay-m1b-2d-unrelated')->assertStatus(500)->assertJsonPath('exception', RuntimeException::class);
        $this->assertCount(1, $this->logged);
    }

    public function test_an_unexpected_form_request_failure_returns_a_generic_reference_with_debug_on_and_off(): void
    {
        $this->signedIn();
        $this->app->afterResolving(StoreSalaryAssignmentRequest::class, function (): void {
            throw new LogicException('Synthetic validation-path failure '.self::AMOUNT.' insert into employee_salary_assignment_lines');
        });

        foreach ([true, false] as $debug) {
            config(['app.debug' => $debug]);
            $this->logged = [];

            $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));
            $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);
        }
    }

    public function test_a_registry_failure_already_sanitized_keeps_its_reference_and_is_logged_once(): void
    {
        $this->signedIn();
        $failure = $this->queryException('XX000');
        $this->mock(SalaryAssignmentRegistry::class, function ($mock) use ($failure): void {
            // The registry's own catch path: translate() logs the restricted diagnostic and returns the sanitized exception.
            $mock->shouldReceive('assign')->once()->andReturnUsing(function () use ($failure): never {
                throw app(SalaryDatabaseErrors::class)->translate($failure);
            });
        });

        $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));

        // One record only: the handler neither reports the sanitized exception nor writes a second diagnostic.
        $this->assertOnlyDiagnostic(SalaryDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => 'XX000', 'constraint' => null]);
    }

    public function test_a_database_failure_escaping_a_controller_read_is_sanitized(): void
    {
        [$company] = $this->signedIn();
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-2D-READ', 'display_name' => 'Synthetic 2D Read']);
        $failures = [$this->queryException('XX000'), $this->queryException('40P01')];
        $this->mock(SalaryAssignmentRegistry::class, function ($mock) use (&$failures): void {
            $mock->shouldReceive('history')->twice()->andReturnUsing(function () use (&$failures): never {
                throw array_shift($failures);
            });
        });
        $uri = '/api/payroll/salary-assignments?employee_id='.$employee->id;

        $reference = $this->assertGeneric($this->getJson($uri));
        $this->assertOnlyDiagnostic(SalaryDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => 'XX000', 'constraint' => null]);

        // A deadlock outside the registry is the sanitized 409; nothing is logged.
        $this->logged = [];
        $conflict = $this->getJson($uri)->assertStatus(409)->assertExactJson(['message' => 'The salary structure changed at the same time. Reload and try again.']);
        $this->assertNoSensitiveContent((string) $conflict->getContent());
        $this->assertSame([], $this->logged);
    }

    public function test_http_exception_messages_are_replaced_unless_trusted_and_only_safe_headers_are_kept(): void
    {
        $this->signedIn();
        $this->failInRouteMiddleware(
            new HttpException(409, 'Synthetic conflict on '.self::AMOUNT),
            new HttpException(429, 'Synthetic throttle '.self::AMOUNT, null, ['Retry-After' => '30', 'X-RateLimit-Limit' => '60', 'X-Synthetic-Detail' => self::AMOUNT]),
            new HttpException(503, 'Synthetic outage '.self::AMOUNT),
            new NotFoundHttpException('No query results for model [App\Models\EmployeeSalaryAssignmentLine] '.self::AMOUNT),
            new AuthorizationException('Synthetic denial '.self::AMOUNT),
            new TokenMismatchException('Synthetic CSRF mismatch '.self::AMOUNT),
            new ConflictHttpException('The salary assignment changed since it was loaded. Reload and try again.'),
        );
        $expected = [
            [409, 'The salary records changed. Reload and try again.'],
            [429, 'Too many requests. Try again later.'],
            [503, 'The service is temporarily unavailable.'],
            [404, 'The requested salary record or endpoint was not found.'],
            [403, 'This action is not authorized.'],
            [419, 'The session has expired. Reload the page and try again.'],
            [409, 'The salary assignment changed since it was loaded. Reload and try again.'],
        ];

        foreach ($expected as $index => [$status, $message]) {
            $response = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus($status)->assertExactJson(['message' => $message]);
            $this->assertNoSensitiveContent((string) $response->getContent());
            if ($index === 1) {
                $this->assertSame('30', $response->headers->get('Retry-After'));
                $this->assertSame('60', $response->headers->get('X-RateLimit-Limit'));
                $this->assertNull($response->headers->get('X-Synthetic-Detail'));
            }
        }
        $this->assertSame([], $this->logged);
    }

    public function test_custom_authentication_and_validation_messages_cannot_expose_submitted_amounts(): void
    {
        $this->signedIn();
        $this->failInRouteMiddleware(
            new AuthenticationException('Unauthenticated while saving '.self::AMOUNT),
            ValidationException::withMessages([
                'lines.0.monthly_amount' => 'The amount '.self::AMOUNT.' is above the synthetic limit.',
                'reason' => 'A reason is required.',
            ]),
        );

        $this->postJson('/api/payroll/salary-assignments', $this->body())->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

        $refused = $this->postJson('/api/payroll/salary-assignments', $this->body())
            ->assertUnprocessable()
            ->assertJsonPath('message', SalaryRequestExceptions::INVALID_VALUE_MESSAGE.' (and 1 more error)');
        $this->assertSame([
            'lines.0.monthly_amount' => [SalaryRequestExceptions::INVALID_VALUE_MESSAGE],
            'reason' => ['A reason is required.'],
        ], $refused->json('errors'));
        $this->assertNoSensitiveContent((string) $refused->getContent());
        $this->assertSame([], $this->logged);
    }

    public function test_a_logging_failure_returns_the_generic_response_without_fallback_reporting(): void
    {
        $this->signedIn();
        $logger = new class
        {
            /** @var list<array{0: string, 1: mixed, 2: mixed}> */
            public array $attempts = [];

            /**
             * @param  array<int, mixed>  $arguments
             */
            public function __call(string $method, array $arguments): never
            {
                $this->attempts[] = [$method, $arguments[0] ?? null, $arguments[1] ?? null];

                throw new RuntimeException('Synthetic log outage 987654.32');
            }
        };
        Log::swap($logger);
        // Fakes are installed before the first request, so no controller is resolved with the real registry.
        $failure = $this->queryException('XX000');
        $this->mock(SalaryAssignmentRegistry::class, function ($mock) use ($failure): void {
            $mock->shouldReceive('void')->once()->andReturnUsing(function () use ($failure): never {
                throw app(SalaryDatabaseErrors::class)->translate($failure);
            });
        });
        $this->app->afterResolving(StoreSalaryAssignmentRequest::class, function (): void {
            throw new LogicException('Synthetic validation-path failure '.self::AMOUNT);
        });

        // Our own diagnostic cannot be written.
        $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));
        // The registry's diagnostic cannot be written either (translate() throws the logging failure).
        $this->assertGeneric($this->postJson('/api/payroll/salary-assignments/'.self::ULID.'/void', ['reason' => 'Synthetic', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']));

        // Only restricted diagnostic writes were attempted: the original exceptions never reached the default report.
        $this->assertNotEmpty($logger->attempts);
        foreach ($logger->attempts as [$method, $message, $context]) {
            $this->assertSame('error', $method);
            $this->assertContains($message, [SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, SalaryDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE]);
            $this->assertRestrictedDiagnostic((string) $message, (array) $context);
        }
    }

    public function test_expected_salary_errors_keep_their_status_without_debug_detail(): void
    {
        // 401 before sign-in.
        $this->postJson('/api/payroll/salary-assignments', $this->body())->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

        // 404 and 405 are raised by the router before any route middleware; Allow is kept.
        $this->postJson('/api/payroll/components/not-a-ulid/deactivate', ['reason' => 'Synthetic'])
            ->assertNotFound()->assertExactJson(['message' => 'The requested salary record or endpoint was not found.']);
        $notAllowed = $this->putJson('/api/payroll/components/'.self::ULID, ['name' => 'Synthetic'])
            ->assertStatus(405)->assertExactJson(['message' => 'This method is not supported for this salary endpoint.']);
        $this->assertStringContainsString('PATCH', (string) $notAllowed->headers->get('Allow'));

        // 403 from the grant middleware is unchanged.
        $company = Company::query()->create(['company_name' => 'Synthetic 2D No Grant', 'status' => 'Active']);
        $this->signInFor($company, false);
        $this->postJson('/api/payroll/salary-assignments', $this->body())->assertForbidden()
            ->assertExactJson(['message' => 'This action is not authorized for the active company.', 'action' => AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE]);

        // 422 keeps the field errors; a JSON number is not accepted as an amount.
        $this->signedIn();
        $invalid = $this->body();
        $invalid['lines'][0]['monthly_amount'] = 987654.32;
        $refused = $this->postJson('/api/payroll/salary-assignments', $invalid)->assertUnprocessable()->assertJsonValidationErrors(['lines.0.monthly_amount'])->assertJsonMissingPath('trace');
        $this->assertNoSensitiveContent((string) $refused->getContent());

        $this->assertSame([], $this->logged);
    }

    public function test_a_registry_conflict_keeps_only_its_trusted_message(): void
    {
        // Separate test (PAY-M1b-2T-F1): the fake registry is bound before any request resolves the controller,
        // because Laravel keeps the controller instance resolved for a route.
        $this->mock(SalaryAssignmentRegistry::class, function ($mock): void {
            $mock->shouldReceive('assign')->once()->andThrow(new ConflictHttpException('The salary assignment changed since it was loaded. Reload and try again.'));
        });
        $this->signedIn();

        $conflict = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(409)
            ->assertExactJson(['message' => 'The salary assignment changed since it was loaded. Reload and try again.']);
        $this->assertNoSensitiveContent((string) $conflict->getContent());
        $this->assertSame([], $this->logged);
    }

    // PAY-M1b-CFG-1 (SEC-A, SEC-B, SEC-C).

    public function test_salary_request_identification_is_byte_safe_and_boundary_exact(): void
    {
        foreach (['/api/payroll/components/%FF', '/API/Payroll/Subcategories', '/api/payroll%2Fsalary-assignments', '/api//payroll//components/', '/api/payroll/salary-assignments/%C3%28/void'] as $path) {
            $this->assertTrue(SalaryRequestExceptions::isSalaryRequest(Request::create($path, 'POST')), $path);
        }
        foreach (['/api/payroll/components-other', '/api/payroll/componentsx', '/api/payroll/subcategoriesx/1', '/api/payroll/salary-assignments-export', '/api/payroll', '/api/payrollx/components'] as $path) {
            $this->assertFalse(SalaryRequestExceptions::isSalaryRequest(Request::create($path, 'POST')), $path);
        }

        // Invalid UTF-8 in a salary path: Laravel's global ValidatePathEncoding middleware rejects it before routing
        // (400, "Malformed URL."). The path is still identified as salary, so the response is the fixed salary message
        // without the framework message or debug detail, and nothing is logged.
        $malformed = $this->postJson('/api/payroll/components/%FF/deactivate', ['reason' => 'Synthetic'])
            ->assertStatus(400)->assertExactJson(['message' => 'The request is not valid.']);
        $this->assertStringNotContainsStringIgnoringCase('Malformed', (string) $malformed->getContent());
        $this->assertNoSensitiveContent((string) $malformed->getContent());
        $this->assertSame([], $this->logged);
    }

    public function test_unexpected_validation_keys_and_reflected_values_are_not_exposed(): void
    {
        $this->signedIn();
        $this->failInRouteMiddleware(ValidationException::withMessages([
            'zq_unknown_key' => 'Leaked zqsecretvalue',
            'Zq Bad Key!' => 'Leaked zqsecretvalue',
            'reason' => 'The reason Synthetic salary change is not allowed.',
            'name' => 'A name is required.',
            'lines.0' => 'Each line needs only a salary head and a monthly amount.',
        ]));

        $response = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertUnprocessable();
        $this->assertSame([
            'request' => [SalaryRequestExceptions::UNTRUSTED_KEY_MESSAGE],
            'reason' => [SalaryRequestExceptions::INVALID_VALUE_MESSAGE],
            'name' => ['A name is required.'],
            'lines.0' => ['Each line needs only a salary head and a monthly amount.'],
        ], $response->json('errors'));
        $this->assertSame(SalaryRequestExceptions::UNTRUSTED_KEY_MESSAGE.' (and 3 more errors)', $response->json('message'));
        foreach (['zq', 'Synthetic salary change'] as $marker) {
            $this->assertStringNotContainsStringIgnoringCase($marker, (string) $response->getContent());
        }
        $this->assertNoSensitiveContent((string) $response->getContent());
        $this->assertSame([], $this->logged);
    }

    public function test_http_response_exceptions_from_middleware_keep_only_status_and_safe_headers(): void
    {
        $this->signedIn();
        $this->failInRouteMiddleware(
            new HttpResponseException(response()->json(['secret' => self::AMOUNT, 'sql' => 'insert into employee_salary_assignment_lines'], 429, [
                'Retry-After' => '30', 'X-RateLimit-Limit' => '60', 'X-Synthetic-Detail' => self::AMOUNT, 'Set-Cookie' => 'zqcookie=987654.32',
            ])),
            new HttpResponseException(response('Synthetic body '.self::AMOUNT, 405, ['Allow' => 'GET, PATCH'])),
            new HttpResponseException(response('Synthetic body', 503, ['Retry-After' => 'soon '.self::AMOUNT])),
            new HttpResponseException(response()->json(['secret' => self::AMOUNT], 418)),
            new HttpResponseException(response('Synthetic success '.self::AMOUNT, 200)),
            new HttpResponseException(redirect('https://example.test/'.self::AMOUNT)),
        );

        $throttled = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(429)->assertExactJson(['message' => 'Too many requests. Try again later.']);
        $this->assertSame(['30', '60'], [$throttled->headers->get('Retry-After'), $throttled->headers->get('X-RateLimit-Limit')]);
        $this->assertNull($throttled->headers->get('X-Synthetic-Detail'));
        $this->assertNull($throttled->getCookie('zqcookie', false));
        $this->assertNoSensitiveContent((string) $throttled->getContent());

        $notAllowed = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(405)->assertExactJson(['message' => 'This method is not supported for this salary endpoint.']);
        $this->assertSame('GET, PATCH', $notAllowed->headers->get('Allow'));
        // An allowed header whose value has an unexpected shape is dropped.
        $unavailable = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(503)->assertExactJson(['message' => 'The service is temporarily unavailable.']);
        $this->assertNull($unavailable->headers->get('Retry-After'));
        $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(418)->assertExactJson(['message' => 'The request could not be completed.']);
        $this->assertSame([], $this->logged);

        // A non-error status is unexpected for a salary endpoint: generic 500 with a reference and one restricted record each.
        $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));
        $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);
        $this->logged = [];
        $redirect = $this->postJson('/api/payroll/salary-assignments', $this->body());
        $reference = $this->assertGeneric($redirect);
        $this->assertNull($redirect->headers->get('Location'));
        $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);
    }

    public function test_unrelated_http_response_exceptions_pass_through_and_normal_salary_responses_are_unchanged(): void
    {
        // Laravel 13 route middleware must be a class string; the exception is thrown from middleware, so it reaches the handler.
        Route::get('/api/pay-m1b-cfg1-unrelated', fn () => 'not reached')->middleware(SalaryCfg1UnrelatedPassthroughMiddleware::class);

        $passthrough = $this->get('/api/pay-m1b-cfg1-unrelated')->assertStatus(409);
        $this->assertSame('Unrelated passthrough body', $passthrough->getContent());
        $this->assertSame('kept', $passthrough->headers->get('X-Unrelated'));

        $this->signedIn();
        $this->getJson('/api/payroll/components')->assertOk()->assertJsonStructure(['purposes', 'data']);
        $this->assertSame([], $this->logged);
    }

    // PAY-M1c-SEC: controller-path HttpResponseException (ProtectSalaryResponses).

    public function test_the_salary_response_middleware_is_innermost_on_all_14_salary_routes(): void
    {
        $router = app('router');
        $routes = array_values(array_filter(
            $router->getRoutes()->getRoutes(),
            fn ($route): bool => is_string($route->getName()) && preg_match('/^api\.payroll\.(subcategories|components|salary-assignments)\./', $route->getName()) === 1,
        ));
        $this->assertCount(14, $routes);
        foreach ($routes as $route) {
            // The resolved order Laravel runs, not the declaration order.
            $middleware = array_values($router->gatherRouteMiddleware($route));
            $this->assertSame(ProtectSalaryResponses::class, end($middleware), $route->getName());
            $grant = array_search(RequireAttendancePayrollAction::class.':'.AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, $middleware, true);
            $this->assertIsInt($grant, $route->getName());
            $this->assertSame(count($middleware) - 2, $grant, $route->getName());
        }
    }

    public function test_controller_path_http_response_exceptions_are_sanitized(): void
    {
        $this->signedIn();
        $queue = [
            new HttpResponseException(response()->json(['secret' => self::AMOUNT, 'sql' => 'insert into employee_salary_assignment_lines'], 422, [
                'X-Synthetic-Detail' => self::AMOUNT, 'Set-Cookie' => 'zqcookie=987654.32',
            ])),
            new HttpResponseException(response('Synthetic body '.self::AMOUNT, 503, [
                'Retry-After' => '30', 'X-RateLimit-Limit' => '60', 'Allow' => 'GET <script>', 'X-Other' => self::AMOUNT,
            ])),
            new HttpResponseException(redirect('https://example.test/'.self::AMOUNT)),
        ];
        // Thrown by the registry inside the controller: Laravel's Route::run() catches it, not the exception handler.
        $this->mock(SalaryAssignmentRegistry::class, function ($mock) use (&$queue): void {
            $mock->shouldReceive('assign')->times(3)->andReturnUsing(function () use (&$queue): never {
                throw array_shift($queue);
            });
        });

        $unprocessable = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(422)->assertExactJson(['message' => 'The request could not be completed.']);
        $this->assertNull($unprocessable->headers->get('X-Synthetic-Detail'));
        $this->assertNull($unprocessable->getCookie('zqcookie', false));
        $this->assertNoSensitiveContent((string) $unprocessable->getContent());

        $unavailable = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(503)->assertExactJson(['message' => 'The service is temporarily unavailable.']);
        $this->assertSame(['30', '60'], [$unavailable->headers->get('Retry-After'), $unavailable->headers->get('X-RateLimit-Limit')]);
        $this->assertNull($unavailable->headers->get('Allow'), 'An allowed header with an invalid value is dropped.');
        $this->assertNull($unavailable->headers->get('X-Other'));
        $this->assertNoSensitiveContent((string) $unavailable->getContent());
        $this->assertSame([], $this->logged);

        // A redirect is not a salary response: generic 500 with a reference, no Location, one restricted record.
        $redirect = $this->postJson('/api/payroll/salary-assignments', $this->body());
        $reference = $this->assertGeneric($redirect);
        $this->assertNull($redirect->headers->get('Location'));
        $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);
    }

    public function test_a_form_request_hook_http_response_exception_is_sanitized(): void
    {
        $this->signedIn();
        // Thrown while the controller's Form Request is resolved, which also happens inside Route::run().
        $this->app->afterResolving(StoreSalaryAssignmentRequest::class, function (): void {
            throw new HttpResponseException(response()->json(['secret' => self::AMOUNT], 409, ['X-Synthetic' => self::AMOUNT]));
        });

        $conflict = $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(409)
            ->assertExactJson(['message' => 'The salary records changed. Reload and try again.']);
        $this->assertNull($conflict->headers->get('X-Synthetic'));
        $this->assertNoSensitiveContent((string) $conflict->getContent());
        $this->assertSame([], $this->logged);
    }

    public function test_handler_rendered_salary_errors_pass_the_middleware_unchanged_and_are_logged_once(): void
    {
        $this->signedIn();
        $failures = [
            new ConflictHttpException('The salary assignment changed since it was loaded. Reload and try again.'),
            new RuntimeException('Synthetic failure '.self::AMOUNT),
        ];
        $this->mock(SalaryAssignmentRegistry::class, function ($mock) use (&$failures): void {
            $mock->shouldReceive('assign')->twice()->andReturnUsing(function () use (&$failures): never {
                throw array_shift($failures);
            });
        });

        // A validation error keeps its D-3B-13 field key; it is not rebuilt by the middleware.
        $this->getJson('/api/payroll/salary-assignments/status?as_of=2026-02-30')->assertUnprocessable()
            ->assertJsonValidationErrors(['as_of'])->assertJsonMissingValidationErrors(['request']);
        // The trusted conflict message is kept (the middleware would otherwise use the fixed 409 text).
        $this->postJson('/api/payroll/salary-assignments', $this->body())->assertStatus(409)
            ->assertExactJson(['message' => 'The salary assignment changed since it was loaded. Reload and try again.']);
        $this->assertSame([], $this->logged);

        // An unexpected failure keeps the handler's reference and is logged exactly once (not again by the middleware).
        $reference = $this->assertGeneric($this->postJson('/api/payroll/salary-assignments', $this->body()));
        $this->assertOnlyDiagnostic(SalaryRequestExceptions::DIAGNOSTIC_LOG_MESSAGE, ['reference' => $reference, 'sqlstate' => null, 'constraint' => null]);
    }

    public function test_normal_salary_responses_and_access_control_are_unchanged(): void
    {
        $this->getJson('/api/payroll/salary-assignments/status')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        $company = Company::query()->create(['company_name' => 'Synthetic SEC No Grant', 'status' => 'Active']);
        $this->signInFor($company, false);
        $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'SECNORMAL', 'name' => 'Synthetic normal'])->assertForbidden()
            ->assertExactJson(['message' => 'This action is not authorized for the active company.', 'action' => AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE]);

        $this->signedIn();
        $created = $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'SECNORMAL', 'name' => 'Synthetic normal'])
            ->assertCreated()->assertJsonPath('code', 'SECNORMAL')->assertJsonPath('active', true);
        $this->assertSame(['id', 'kind', 'code', 'name', 'display_order', 'active', 'deactivated_at'], array_keys($created->json()));
        $this->getJson('/api/payroll/subcategories')->assertOk()->assertJsonPath('data.0.code', 'SECNORMAL');
        $this->assertSame([], $this->logged);
    }

    public function test_unrelated_controller_path_http_response_exceptions_still_pass_through(): void
    {
        Route::get('/api/pay-m1c-sec-unrelated', fn () => throw new HttpResponseException(response('Unrelated controller-path body', 409, ['X-Unrelated' => 'kept'])));

        $response = $this->get('/api/pay-m1c-sec-unrelated')->assertStatus(409);
        $this->assertSame('Unrelated controller-path body', $response->getContent());
        $this->assertSame('kept', $response->headers->get('X-Unrelated'));
        $this->assertSame([], $this->logged);
    }

    public function test_unrelated_routes_keep_the_default_exception_behaviour(): void
    {
        Route::get('/api/pay-m1b-2d-unrelated', fn () => throw new RuntimeException('Synthetic unrelated failure'));

        $this->getJson('/api/pay-m1b-2d-unrelated')
            ->assertStatus(500)
            ->assertJsonPath('message', 'Synthetic unrelated failure')
            ->assertJsonPath('exception', RuntimeException::class);
        $this->assertCount(1, $this->logged);
        $this->assertSame('Synthetic unrelated failure', $this->logged[0]->message);

        foreach (['/api/payroll/subcategories', '/api/payroll/components/'.self::ULID.'/deactivate', '/API/Payroll/Salary-Assignments/', '/api/payroll/salary-assignments/valid-on'] as $path) {
            $this->assertTrue(SalaryRequestExceptions::isSalaryRequest(Request::create($path, 'POST')), $path);
        }
        foreach (['/api/payroll/componentsx', '/api/payroll/salary-assignments-export', '/api/payroll/attendance-handoffs', '/api/pay-m1b-2d-unrelated'] as $path) {
            $this->assertFalse(SalaryRequestExceptions::isSalaryRequest(Request::create($path)), $path);
        }
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function signedIn(): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic 2D Company', 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        AttendancePayrollActionGrant::query()->insert([
            'user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, 'authorized_at' => now(),
        ]);

        return [$company, $user];
    }

    /**
     * The grant check (inside the route middleware) throws the given failures, one per request.
     */
    private function failInRouteMiddleware(Throwable ...$failures): void
    {
        $this->app->instance(AttendancePayrollActionGrantCheck::class, new class($failures) extends AttendancePayrollActionGrantCheck
        {
            /**
             * @param  list<Throwable>  $failures
             */
            public function __construct(private array $failures) {}

            public function allows(string $userId, string $companyId, string $action): bool
            {
                throw array_shift($this->failures) ?? new LogicException('No synthetic failure left.');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return [
            'employee_id' => self::ULID,
            'employment_episode_id' => self::ULID,
            'effective_from_inclusive' => '2026-01-01',
            'reason' => 'Synthetic salary change',
            'expected_latest_version' => null,
            'expected_latest_state' => null,
            'lines' => [['pay_component_id' => self::ULID, 'monthly_amount' => self::AMOUNT]],
        ];
    }

    /**
     * A synthetic driver failure whose message, SQL, bindings and DETAIL carry the fake amount.
     */
    private function queryException(string $state): QueryException
    {
        $driver = new PDOException('SQLSTATE['.$state.']: Synthetic error: 7 ERROR: synthetic DETAIL: Key (monthly_amount)=('.self::AMOUNT.')');
        $driver->errorInfo = [$state, 7, 'ERROR: synthetic failure DETAIL: Key (monthly_amount)=('.self::AMOUNT.')'];

        return new QueryException('pgsql', 'insert into employee_salary_assignment_lines (monthly_amount) values (?)', [self::AMOUNT], $driver);
    }

    /**
     * Exactly {message}, generic with a reference, and nothing sensitive; returns the reference.
     */
    private function assertGeneric(TestResponse $response): string
    {
        $response->assertStatus(500);
        $this->assertSame(['message'], array_keys((array) $response->json()));
        $this->assertMatchesRegularExpression(self::GENERIC, (string) $response->json('message'));
        $this->assertNoSensitiveContent((string) $response->getContent());
        preg_match(self::GENERIC, (string) $response->json('message'), $match);

        return $match[1];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertOnlyDiagnostic(string $message, array $context): void
    {
        $this->assertCount(1, $this->logged, 'Exactly one log record: no duplicate or default exception report.');
        $this->assertSame('error', $this->logged[0]->level);
        $this->assertSame($message, $this->logged[0]->message);
        $this->assertSame($context, $this->logged[0]->context);
        $this->assertRestrictedDiagnostic($this->logged[0]->message, $this->logged[0]->context);
    }

    /**
     * A restricted diagnostic record (D-2A-3): exactly reference, sqlstate and constraint, each in its approved
     * form, and nothing sensitive in the message or values. The approved key name "sqlstate" is allowed here,
     * unlike in client responses.
     *
     * @param  array<array-key, mixed>  $context
     */
    private function assertRestrictedDiagnostic(string $message, array $context): void
    {
        $this->assertSame(['reference', 'sqlstate', 'constraint'], array_keys($context));
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{26}$/', (string) $context['reference']);
        $this->assertTrue($context['sqlstate'] === null || (is_string($context['sqlstate']) && preg_match('/^[0-9A-Z]{5}$/', $context['sqlstate']) === 1));
        $this->assertTrue($context['constraint'] === null || (is_string($context['constraint']) && preg_match('/^[a-z0-9_]{1,63}$/', $context['constraint']) === 1));

        $text = json_encode([$message, $context], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::AMOUNT, $text);
        $this->assertStringNotContainsString('987654', $text);
        // An allow-listed constraint name may legitimately contain a table name, so table names are not rejected here.
        foreach (['SQLSTATE[', 'insert into', 'values (', 'DETAIL', 'Key (', 'bindings', 'trace', 'exception', 'Object(', '.php', 'Synthetic', 'note='] as $fragment) {
            $this->assertStringNotContainsStringIgnoringCase($fragment, $text);
        }
    }

    /**
     * A client response: no SQLSTATE (in any form), SQL, bindings, DETAIL, trace, exception data or submitted values.
     */
    private function assertNoSensitiveContent(string $text): void
    {
        $this->assertStringNotContainsString(self::AMOUNT, $text);
        $this->assertStringNotContainsString('987654', $text);
        foreach (['SQLSTATE', 'insert into', 'DETAIL', 'employee_salary_assignment', 'bindings', 'trace', 'exception', '.php', 'Synthetic', 'note='] as $fragment) {
            $this->assertStringNotContainsStringIgnoringCase($fragment, $text);
        }
    }
}

/**
 * PAY-M1b-CFG-1-T-F1: test-only route middleware for an unrelated (non-salary) route. It throws an
 * HttpResponseException from middleware, so Laravel sends it through the exception handler; the salary callback
 * must leave it alone and the embedded response must pass through unchanged.
 */
final class SalaryCfg1UnrelatedPassthroughMiddleware
{
    public function handle(Request $request, Closure $next): never
    {
        throw new HttpResponseException(response('Unrelated passthrough body', 409, ['X-Unrelated' => 'kept']));
    }
}
