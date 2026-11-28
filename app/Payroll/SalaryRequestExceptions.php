<?php

namespace App\Payroll;

use App\Http\Requests\SalaryRequest;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * PAY-M1b-2D (D6, J4, D-2A-3) and PAY-M1b-2D-F1 (SEC-F1): request-path
 * protection for the salary endpoints only. Registered in bootstrap/app.php as
 * a dontReportWhen callback and a render callback of the application exception
 * handler, the one place Laravel sends every exception from global middleware,
 * routing, route middleware, Form Requests, controllers and registries.
 *
 * For a salary request (also with APP_DEBUG on):
 * - Nothing is reported through the default logger, so an original exception
 *   (SQL, bindings, PostgreSQL DETAIL, trace arguments) is never logged, also
 *   when logging itself fails.
 * - 401 always says "Unauthenticated.".
 * - 422 keeps server-defined field keys and their messages; any other key is
 *   folded into a fixed "request" key (PAY-M1b-CFG-1, SEC-B), and a message that
 *   contains a submitted salary amount or repeats other submitted text is
 *   replaced with a generic one.
 * - Other HTTP exceptions keep their status and the Allow, Retry-After and
 *   rate-limit headers only. Their message is kept only when it is on the
 *   trusted list (the salary conflict messages and the JSON-body messages);
 *   otherwise a fixed message for the status is used.
 * - Anything else returns 500 with a generic message and a reference. The
 *   registry's sanitized failure keeps its reference and is not logged again; a
 *   database failure goes through SalaryDatabaseErrors (sanitized 422/409, or a
 *   restricted diagnostic); any other failure writes only the D-2A-3 fields. If
 *   the diagnostic cannot be written, the client still gets only the generic
 *   message and nothing else is logged.
 * - HttpResponseException (PAY-M1b-CFG-1, SEC-C): a 4xx/5xx status is kept with
 *   only validated safe headers and the fixed message for the status; any other
 *   status becomes the generic 500. Only exceptions that reach the handler are
 *   covered (see httpResponse()). Normal controller responses are untouched.
 *
 * Other routes are not affected. No database query runs here; nothing is retried.
 */
final class SalaryRequestExceptions
{
    public const DIAGNOSTIC_LOG_MESSAGE = 'Salary request failure';

    public const INVALID_VALUE_MESSAGE = 'The value is not valid.';

    public const UNTRUSTED_KEY_MESSAGE = 'The request is not valid.';

    /** Lower-case roots (without slashes) of the 12 salary endpoints; a path matches a root or a slash-delimited descendant. */
    private const ROOTS = ['api/payroll/subcategories', 'api/payroll/components', 'api/payroll/salary-assignments'];

    private const ROUTE_NAME_PREFIXES = ['api.payroll.subcategories.', 'api.payroll.components.', 'api.payroll.salary-assignments.'];

    /** Submitted text shorter than this is not treated as reflected when found inside a message (avoids redacting ordinary words). */
    private const REFLECTION_MIN_LENGTH = 8;

    /** Fixed client messages by status for HTTP exceptions whose own message is not trusted. */
    private const STATUS_MESSAGES = [
        400 => 'The request is not valid.',
        403 => 'This action is not authorized.',
        404 => 'The requested salary record or endpoint was not found.',
        405 => 'This method is not supported for this salary endpoint.',
        409 => 'The salary records changed. Reload and try again.',
        413 => 'The request is too large.',
        415 => 'Send this request as JSON.',
        419 => 'The session has expired. Reload the page and try again.',
        429 => 'Too many requests. Try again later.',
        503 => 'The service is temporarily unavailable.',
    ];

    private const DEFAULT_STATUS_MESSAGE = 'The request could not be completed.';

    /** HTTP exception messages that are approved and may be shown as they are. */
    private const TRUSTED_MESSAGES = [
        400 => [SalaryRequest::MALFORMED_JSON],
        409 => [
            'The salary assignment changed since it was loaded. Reload and try again.',
            'The salary records changed at the same time. Reload and try again.',
            'The salary structure changed at the same time. Reload and try again.',
        ],
        415 => [SalaryRequest::JSON_REQUIRED],
    ];

    public function __construct(private SalaryDatabaseErrors $errors) {}

    /**
     * Matched by path, so failures before routing (global middleware, 404, 405)
     * are covered; the route name is a second check.
     *
     * PAY-M1b-CFG-1 (SEC-A): plain byte comparisons only (no UTF-8 regex), on both
     * the raw and the percent-decoded path, so invalid UTF-8 cannot make a salary
     * path look unrelated. Exact roots and slash-delimited descendants only, so
     * api/payroll/components-other or api/payroll/componentsx do not match.
     */
    public static function isSalaryRequest(mixed $request): bool
    {
        if (! $request instanceof Request) {
            return false;
        }
        $raw = $request->getPathInfo();
        if (self::underSalaryRoot($raw) || self::underSalaryRoot(rawurldecode($raw))) {
            return true;
        }
        $name = $request->route()?->getName();
        if (! is_string($name)) {
            return false;
        }
        foreach (self::ROUTE_NAME_PREFIXES as $prefix) {
            if (str_starts_with(strtolower($name), $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function underSalaryRoot(string $path): bool
    {
        // strtolower is byte-wise and locale-independent (PHP 8.2+); preg_replace without /u never fails on bytes.
        $path = strtolower(trim((string) preg_replace('#/+#', '/', $path), '/'));
        foreach (self::ROOTS as $root) {
            if ($path === $root || str_starts_with($path, $root.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * dontReportWhen callback: true for every exception raised while a salary request is handled.
     */
    public static function suppressReport(): bool
    {
        try {
            return app()->bound('request') && self::isSalaryRequest(app('request'));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Render callback. Null leaves the exception to Laravel's default rendering.
     */
    public function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! self::isSalaryRequest($request)) {
            return null;
        }

        try {
            return match (true) {
                $e instanceof HttpResponseException => $this->httpResponse($e, $request),
                $e instanceof AuthenticationException => new JsonResponse(['message' => 'Unauthenticated.'], 401),
                $e instanceof ValidationException => $this->validation($e->errors(), $e->status, $request),
                $e instanceof HttpExceptionInterface => $this->http($e),
                default => $this->unexpected($e, $request),
            };
        } catch (Throwable) {
            return $this->generic($this->newReference());
        }
    }

    private function http(HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();
        $message = $e instanceof Throwable ? $e->getMessage() : '';
        if (! in_array($message, self::TRUSTED_MESSAGES[$status] ?? [], true)) {
            $message = self::STATUS_MESSAGES[$status] ?? self::DEFAULT_STATUS_MESSAGE;
        }

        return new JsonResponse(['message' => $message], $status, $this->safeHeaders($e->getHeaders()));
    }

    /**
     * PAY-M1b-CFG-1 (SEC-C): a ready-made response is never passed through for a salary request. An error status
     * keeps its status and the validated safe headers with the fixed message for that status; the original body,
     * cookies and other headers are discarded. Any other status is unexpected here: generic 500 with a reference.
     *
     * Laravel's Route::run() returns the embedded response of an HttpResponseException thrown while the controller
     * runs (including Form Request resolution) without calling the exception handler; ProtectSalaryResponses
     * (PAY-M1c-SEC) applies the same policy to such a response when its status is 3xx-5xx. A 2xx response embedded
     * that way cannot be told apart from a normal one, so salary code must not throw HttpResponseException, nor
     * exceptions with their own render() or toResponse() (they bypass this class).
     */
    private function httpResponse(HttpResponseException $e, Request $request): JsonResponse
    {
        return $this->sanitizeEscapedResponse($e->getResponse(), $request);
    }

    /**
     * PAY-M1c-SEC: the one salary policy for a ready-made error response, shared by the exception handler (an
     * HttpResponseException that reaches it) and ProtectSalaryResponses (one that Laravel's Route::run() returned
     * without the handler). Status 400-599: the status, the fixed message for it and the validated safe headers
     * only. Any other status: the generic 500 with a reference and one restricted diagnostic record.
     */
    public function sanitizeEscapedResponse(SymfonyResponse $response, Request $request): JsonResponse
    {
        $status = $response->getStatusCode();
        if ($status >= 400 && $status <= 599) {
            return new JsonResponse(['message' => self::STATUS_MESSAGES[$status] ?? self::DEFAULT_STATUS_MESSAGE], $status, $this->safeHeaders($response->headers->all()));
        }

        return $this->unexpected(new RuntimeException('A salary response with an unexpected status was not returned.'), $request);
    }

    /**
     * Only Allow, Retry-After and rate-limit headers, and only with values of their expected shape, so an allowed
     * header cannot carry other content.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    private function safeHeaders(array $headers): array
    {
        $patterns = [
            'allow' => '/^[A-Z]{3,7}(, ?[A-Z]{3,7}){0,9}$/D',
            'retry-after' => '/^(\d{1,10}|[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT)$/D',
            'x-ratelimit-limit' => '/^\d{1,10}$/D',
            'x-ratelimit-remaining' => '/^\d{1,10}$/D',
            'x-ratelimit-reset' => '/^\d{1,10}$/D',
        ];
        $safe = [];
        foreach ($headers as $name => $value) {
            $key = strtolower((string) $name);
            $value = is_array($value) ? (count($value) === 1 ? reset($value) : null) : $value;
            if (isset($patterns[$key]) && is_scalar($value) && preg_match($patterns[$key], (string) $value) === 1) {
                $safe[$key] = (string) $value;
            }
        }

        return $safe;
    }

    /**
     * Server-defined field keys with their messages, except that a message containing a submitted salary amount
     * (or reflecting other submitted text) is replaced. PAY-M1b-CFG-1 (SEC-B): any key the salary API does not
     * define itself is folded into the fixed "request" key with a fixed message, so client-controlled field names
     * are never reflected, whichever code raised the validation exception.
     *
     * @param  array<string, mixed>  $errors
     */
    private function validation(array $errors, int $status, Request $request): JsonResponse
    {
        $amounts = $this->submittedAmounts($request);
        $values = $this->submittedText($request);
        $safe = [];
        foreach ($errors as $field => $messages) {
            $field = (string) $field;
            if (! SalaryRequest::isServerDefinedKey($field)) {
                $field = SalaryRequest::UNKNOWN_FIELD_KEY;
                $messages = [self::UNTRUSTED_KEY_MESSAGE];
            }
            foreach ((array) $messages as $message) {
                $message = (string) $message;
                if ($this->containsAmount($message, $amounts) || $this->reflects($message, $values)) {
                    $message = self::INVALID_VALUE_MESSAGE;
                }
                if (! in_array($message, $safe[$field] ?? [], true)) {
                    $safe[$field][] = $message;
                }
            }
        }
        $all = array_merge(...array_values($safe ?: [[]]));
        $summary = $all[0] ?? 'The given data was invalid.';
        $more = count($all) - 1;
        if ($more > 0) {
            $summary .= ' (and '.$more.' more '.($more === 1 ? 'error' : 'errors').')';
        }

        return new JsonResponse(['message' => $summary, 'errors' => $safe], $status);
    }

    private function unexpected(Throwable $e, Request $request): JsonResponse
    {
        try {
            $reference = $this->sanitizedReference($e);
            if ($reference === null && ($e instanceof QueryException || $e instanceof PDOException)) {
                $safe = $this->errors->translate($e);
                if ($safe instanceof ValidationException) {
                    return $this->validation($safe->errors(), $safe->status, $request);
                }
                if ($safe instanceof HttpExceptionInterface) {
                    return $this->http($safe);
                }
                $reference = $this->sanitizedReference($safe);
            }
            if ($reference === null) {
                $reference = $this->newReference();
                Log::error(self::DIAGNOSTIC_LOG_MESSAGE, $this->errors->diagnostics($reference, null, null));
            }
        } catch (Throwable) {
            // The diagnostic could not be written. Nothing else is logged; the client gets only the generic message.
            $reference = $this->newReference();
        }

        return $this->generic($reference);
    }

    private function generic(string $reference): JsonResponse
    {
        return new JsonResponse(['message' => SalaryDatabaseErrors::UNEXPECTED_MESSAGE.' Reference: '.$reference.'.'], 500);
    }

    /**
     * The reference of a failure already sanitized (and diagnosed) by SalaryDatabaseErrors::translate().
     */
    private function sanitizedReference(Throwable $e): ?string
    {
        $pattern = '/^'.preg_quote(SalaryDatabaseErrors::UNEXPECTED_MESSAGE, '/').' Reference: ([0-9A-Z]{26})\.$/D';
        if ($e::class === RuntimeException::class && $e->getPrevious() === null && preg_match($pattern, $e->getMessage(), $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Every monthly_amount value submitted in the request, from the original body and the normalized input.
     *
     * @return list<string>
     */
    private function submittedAmounts(Request $request): array
    {
        $amounts = [];
        $collect = function (mixed $value) use (&$collect, &$amounts): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $item) {
                if ($key === 'monthly_amount' && (is_string($item) || is_int($item) || is_float($item))) {
                    $text = is_string($item) ? trim($item) : (string) json_encode($item);
                    if ($text !== '') {
                        $amounts[] = $text;
                    }
                }
                $collect($item);
            }
        };
        $collect(json_decode($request->getContent(), true, 64, JSON_BIGINT_AS_STRING));
        $collect($request->all());

        return array_values(array_unique($amounts));
    }

    /**
     * Every submitted text value of at least REFLECTION_MIN_LENGTH characters (original body and normalized input),
     * used only to detect a validation message that repeats submitted content.
     *
     * @return list<string>
     */
    private function submittedText(Request $request): array
    {
        $values = [];
        $collect = function (mixed $value) use (&$collect, &$values): void {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $collect($item);
                }

                return;
            }
            if (is_string($value) || is_int($value) || is_float($value)) {
                $text = trim((string) $value);
                if (strlen($text) >= self::REFLECTION_MIN_LENGTH) {
                    $values[] = $text;
                }
            }
        };
        $collect(json_decode($request->getContent(), true, 64, JSON_BIGINT_AS_STRING));
        $collect($request->all());

        return array_values(array_unique($values));
    }

    /**
     * @param  list<string>  $values
     */
    private function reflects(string $message, array $values): bool
    {
        foreach ($values as $value) {
            if (stripos($message, $value) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $amounts
     */
    private function containsAmount(string $message, array $amounts): bool
    {
        foreach ($amounts as $amount) {
            if (preg_match('/(?<![0-9.])'.preg_quote($amount, '/').'(?![0-9])(?!\.[0-9])/', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    private function newReference(): string
    {
        return strtoupper((string) Str::ulid());
    }
}
