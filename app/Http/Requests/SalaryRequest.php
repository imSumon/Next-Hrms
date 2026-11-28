<?php

namespace App\Http\Requests;

use App\Payroll\SalaryAssignmentRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use JsonException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * PAY-M1b-2C: shared shape checks for salary endpoints.
 * PAY-M1b-2D-F1 (D-2D-1 to D-2D-4): strict, presence-based checks.
 *
 * - Mutations (POST, PATCH) accept a JSON object body only (415 for another
 *   content type, 400 for malformed JSON or a non-object body) and no query
 *   parameters. Route identifiers stay in the path. GET endpoints read only
 *   their query parameters.
 * - A protected, system-set or unknown field is refused whenever its key is
 *   present, whatever its value (null, "", [], false, 0), at the top level and
 *   inside salary lines.
 * - expected_latest_version and the salary amounts are checked against the
 *   original JSON body, before TrimStrings and ConvertEmptyStringsToNull can
 *   change them: the version must be JSON null or a positive JSON integer, and
 *   an amount must be a JSON string in the approved decimal format with no
 *   surrounding whitespace. Nothing is cast or coerced.
 * - Names and reasons keep the global trimming; a whitespace-only reason
 *   becomes empty and is refused by the required rule.
 *
 * Business rules stay in the salary registries, which re-check every field.
 * Authorization is enforced by route middleware, not here.
 */
abstract class SalaryRequest extends FormRequest
{
    protected const ULID = 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D';

    protected const AMOUNT = 'regex:/^\d{1,12}(\.\d{1,2})?$/D';

    public const JSON_REQUIRED = 'Send this request as a JSON object with the Content-Type application/json.';

    public const MALFORMED_JSON = 'The request body must be a valid JSON object.';

    private const AMOUNT_PATTERN = '/^\d{1,12}(\.\d{1,2})?$/D';

    private const SYSTEM_MESSAGE = 'This field is set by the system and cannot be sent.';

    /** PAY-M1b-CFG-1 (SEC-B): unknown client field names are never reflected; they are reported under this fixed key. */
    public const UNKNOWN_FIELD_KEY = 'request';

    public const UNKNOWN_MESSAGE = 'The request contains a field that cannot be supplied.';

    private const QUERY_MESSAGE = 'Query parameters are not accepted for this request; send the fields in the JSON body.';

    private const VERSION_MESSAGE = 'The expected version must be null or a whole number of 1 or more.';

    private const STATE_MESSAGE = 'The expected latest state must be current, closed, voided or null.';

    private const COMBINATION_MESSAGE = 'The expected latest version and state must both be null (no salary yet) or both be set.';

    private const AMOUNT_MESSAGE = 'The amount must be a decimal string of zero or more with at most 12 digits and 2 decimal places.';

    public const LINE_MESSAGE = 'Each line needs only a salary head and a monthly amount.';

    /** Server-generated identity, company, version, audit and state fields, never accepted from a client. */
    public const SYSTEM_FIELDS = [
        'id', 'company_id', 'version', 'line_count', 'previous_assignment_id', 'currency', 'source',
        'created_by_user_id', 'closed_by_user_id', 'voided_by_user_id', 'deactivated_by_user_id', 'acting_user_id',
        'effective_from', 'effective_to', 'effective_until_inclusive', 'closed_at', 'voided_at', 'void_reason',
        'active', 'deactivated_at', 'created_at', 'updated_at', 'state',
    ];

    public const LINE_FIELDS = ['pay_component_id', 'monthly_amount'];

    public const LINE_SYSTEM_FIELDS = ['id', 'company_id', 'salary_assignment_id', 'created_at', 'updated_at'];

    /**
     * Every top-level field name the salary API itself may use as a validation key: request fields, protected
     * classification fields and the registry error keys. Anything else is client-controlled and never reflected.
     */
    public const SERVER_FIELDS = [
        'request', 'query', 'kind', 'code', 'name', 'display_order', 'subcategory_id', 'purpose', 'calculation', 'payroll_usage',
        'reason', 'employee_id', 'employment_episode_id', 'effective_from_inclusive', 'expected_latest_version', 'expected_latest_state',
        'lines', 'restore_from_assignment_id', 'date', 'assignment_id', 'head_id', 'acting_user_id',
        // PAY-M1c-3B (D-3B-13): Salary Assignment Status report query fields.
        'as_of', 'search', 'department_id', 'status', 'page', 'per_page',
    ];

    /** The original JSON body of a mutation, decoded without normalization. */
    private ?stdClass $original = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * PAY-M1b-CFG-1 (SEC-B): true only for a validation key the salary API itself defines: a server field, a
     * system field, or lines.<position>[.<line field>]. Used by SalaryRequestExceptions for every salary 422.
     */
    public static function isServerDefinedKey(string $key): bool
    {
        if (in_array($key, array_merge(self::SERVER_FIELDS, self::SYSTEM_FIELDS), true)) {
            return true;
        }
        $lineFields = implode('|', array_merge(self::LINE_FIELDS, self::LINE_SYSTEM_FIELDS));

        return preg_match('/^lines\.\d{1,3}(\.('.$lineFields.'))?$/D', $key) === 1;
    }

    /**
     * @return list<string>
     */
    abstract protected function allowedFields(): array;

    /**
     * Additional fields this request refuses with the system-field message (for example classification fields).
     *
     * @return list<string>
     */
    protected function protectedFields(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function fieldRules(): array;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->fieldRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.array' => self::LINE_MESSAGE,
            'lines.*.monthly_amount.string' => self::AMOUNT_MESSAGE,
            'lines.*.monthly_amount.regex' => self::AMOUNT_MESSAGE,
        ];
    }

    /**
     * Mutations: JSON object body only. Runs after route middleware (authentication and the grant), before validation.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->isMutation()) {
            return;
        }
        if (! $this->isJson()) {
            throw new UnsupportedMediaTypeHttpException(self::JSON_REQUIRED);
        }
        try {
            $body = json_decode($this->getContent(), false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new BadRequestHttpException(self::MALFORMED_JSON);
        }
        if (! $body instanceof stdClass) {
            throw new BadRequestHttpException(self::MALFORMED_JSON);
        }
        $this->original = $body;
    }

    /**
     * Mutations validate the JSON body only (never merged with the query string); GET requests validate the query only.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->isMutation() ? $this->json()->all() : $this->query->all();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ($this->strictErrors() as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        });
    }

    /**
     * The allowed fields from the validated source (absent fields stay absent; null stays null).
     *
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    public function payload(array $except = []): array
    {
        $payload = [];
        $input = $this->validationData();
        foreach (array_diff($this->allowedFields(), $except) as $field) {
            if (array_key_exists($field, $input)) {
                $payload[$field] = $input[$field];
            }
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    protected function reasonRule(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    /**
     * @return array<string, mixed>
     */
    protected function lineRules(): array
    {
        return [
            'lines' => ['required', 'array', 'list'],
            'lines.*' => ['array'],
            'lines.*.pay_component_id' => ['required', 'string', self::ULID],
            'lines.*.monthly_amount' => ['required', 'string', self::AMOUNT],
        ];
    }

    /**
     * Both preconditions are required to be present; their types and combination are checked against the
     * original JSON (D-2D-2, D-C03B). The registry checks them again under its locks.
     *
     * @return array<string, mixed>
     */
    protected function expectedVersionRule(): array
    {
        return ['expected_latest_version' => ['present'], 'expected_latest_state' => ['present']];
    }

    private function isMutation(): bool
    {
        return ! $this->isMethodSafe();
    }

    /**
     * Presence-based field checks plus the D-2D-2 and D-2D-4 checks on the original JSON values.
     *
     * @return array<string, string>
     */
    private function strictErrors(): array
    {
        if (! $this->isMutation()) {
            return $this->fieldErrors(array_keys($this->query->all()), $this->allowedFields(), array_merge(self::SYSTEM_FIELDS, $this->protectedFields()), '');
        }

        $body = $this->original ?? new stdClass;
        $errors = $this->query->count() > 0 ? ['query' => self::QUERY_MESSAGE] : [];
        $errors += $this->fieldErrors(array_keys(get_object_vars($body)), $this->allowedFields(), array_merge(self::SYSTEM_FIELDS, $this->protectedFields()), '');

        if (in_array('expected_latest_version', $this->allowedFields(), true) && property_exists($body, 'expected_latest_version')) {
            $version = $body->expected_latest_version;
            if (! ($version === null || (is_int($version) && $version >= 1))) {
                $errors['expected_latest_version'] = self::VERSION_MESSAGE;
            }
        }
        if (in_array('expected_latest_state', $this->allowedFields(), true) && property_exists($body, 'expected_latest_state')) {
            $state = $body->expected_latest_state;
            if (! ($state === null || (is_string($state) && in_array($state, SalaryAssignmentRegistry::STATES, true)))) {
                $errors['expected_latest_state'] = self::STATE_MESSAGE;
            } elseif (! isset($errors['expected_latest_version']) && property_exists($body, 'expected_latest_version')
                && ($state === null) !== ($body->expected_latest_version === null)) {
                $errors['expected_latest_state'] = self::COMBINATION_MESSAGE;
            }
        }
        if (in_array('lines', $this->allowedFields(), true) && property_exists($body, 'lines')) {
            $errors += $this->lineErrors($body->lines);
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function lineErrors(mixed $lines): array
    {
        if (! is_array($lines) || ! array_is_list($lines)) {
            return is_object($lines) || is_array($lines) ? ['lines' => 'The lines must be a list of salary lines.'] : [];
        }
        $errors = [];
        foreach ($lines as $index => $line) {
            if (! $line instanceof stdClass) {
                $errors['lines.'.$index] = self::LINE_MESSAGE;

                continue;
            }
            $errors += $this->fieldErrors(array_keys(get_object_vars($line)), self::LINE_FIELDS, self::LINE_SYSTEM_FIELDS, 'lines.'.$index.'.');
            if (property_exists($line, 'monthly_amount')) {
                $amount = $line->monthly_amount;
                if (! is_string($amount) || preg_match(self::AMOUNT_PATTERN, $amount) !== 1) {
                    $errors['lines.'.$index.'.monthly_amount'] = self::AMOUNT_MESSAGE;
                }
            }
        }

        return $errors;
    }

    /**
     * @param  list<int|string>  $present
     * @param  list<string>  $allowed
     * @param  list<string>  $system
     * @return array<string, string>
     */
    private function fieldErrors(array $present, array $allowed, array $system, string $prefix): array
    {
        $errors = [];
        foreach ($present as $field) {
            $field = (string) $field;
            if (! in_array($field, $allowed, true)) {
                if (in_array($field, $system, true)) {
                    // Server-defined protected names may be reported by name.
                    $errors[$prefix.$field] = self::SYSTEM_MESSAGE;
                } elseif ($prefix === '') {
                    $errors[self::UNKNOWN_FIELD_KEY] = self::UNKNOWN_MESSAGE;
                } else {
                    // Nested: the line position only (from the validated list), never the client's key.
                    $errors[rtrim($prefix, '.')] = self::LINE_MESSAGE;
                }
            }
        }

        return $errors;
    }
}
