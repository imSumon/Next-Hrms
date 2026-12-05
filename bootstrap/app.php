<?php

use App\Http\Middleware\RequireLocalTestDatabase;
use App\Http\Middleware\RequireUatDatabase;
use App\Payroll\SalaryRequestExceptions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequireLocalTestDatabase::class);
        // PAY-M1c-T1D-1S: prepended after, so it runs first; the test guard above is unchanged.
        $middleware->prepend(RequireUatDatabase::class);
        // M4-B4H-05E: the HR decision file is hashed byte-for-byte (SHA-256); only this field is never trimmed.
        $middleware->trimStrings(except: ['artifact']);
        // M1-COMMON-ACCESS (D-LOCAL-01): the local HTTPS entry (Apache, Require local) forwards to the
        // loopback frontend. Only the guarded UAT launcher sets this flag; then only X-Forwarded-Proto
        // from 127.0.0.1 is trusted, so redirects stay on https. Off everywhere else, including production.
        if (getenv('HRMS_TRUST_LOOPBACK_PROXY') === '1') {
            $middleware->trustProxies(at: ['127.0.0.1'], headers: Request::HEADER_X_FORWARDED_PROTO);
        }
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('api/*')) {
                return null;
            }

            return '/login';
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // PAY-M1b-2D: salary endpoints only; other routes keep the default behaviour.
        $exceptions->dontReportWhen(fn (Throwable $e): bool => SalaryRequestExceptions::suppressReport());
        $exceptions->render(fn (Throwable $e, Request $request) => app(SalaryRequestExceptions::class)->render($e, $request));
    })->create();
