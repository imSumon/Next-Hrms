<?php

namespace App\Http\Requests;

use App\Employees\EmploymentAssignmentRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Records one or more employment facts taking effect on one date. Only the
 * fact fields present in the request change. Identity, source, actor,
 * episode and closing fields are never accepted from the payload.
 */
class StoreEmploymentAssignmentRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('reason')) {
            $this->merge(['reason' => trim((string) $this->input('reason'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id' => ['prohibited'],
            'company_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'employment_episode_id' => ['prohibited'],
            'fact_kind' => ['prohibited'],
            'source' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'closed_by_user_id' => ['prohibited'],
            'acting_user_id' => ['prohibited'],
            'effective_to' => ['prohibited'],
            'closed_at' => ['prohibited'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'department_id' => ['sometimes', 'required', 'string', self::ULID],
            'designation_id' => ['sometimes', 'required', 'string', self::ULID],
            'branch_id' => ['sometimes', 'required', 'string', self::ULID],
            'location_node_id' => ['sometimes', 'nullable', 'string', self::ULID],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            '*.prohibited' => 'This field is set by the system and cannot be sent.',
            'effective_from.required' => 'Effective date is required.',
            'effective_from.date_format' => 'Effective date must be a date (YYYY-MM-DD).',
            'reason.required' => 'A reason is required.',
            'reason.regex' => 'A reason is required.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->changes() === []) {
                $validator->errors()->add('changes', 'Provide at least one of department, designation, branch or location.');
            }
        });
    }

    /**
     * Present fact fields only. location_node_id may be null (end the location).
     *
     * @return array<string, ?string>
     */
    public function changes(): array
    {
        $changes = [];
        foreach (array_keys(EmploymentAssignmentRegistry::FIELDS) as $field) {
            if ($this->exists($field)) {
                $value = $this->input($field);
                $changes[$field] = $value === null ? null : (string) $value;
            }
        }

        return $changes;
    }
}
