<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GAP-P1-WO-01: one request assigns the same weekly-off weekdays to one or
 * more employees (bulk is all-or-nothing). An empty weekdays list is an
 * explicit "no weekly off".
 */
class StoreEmployeeWeeklyOffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('effective_to') && is_string($this->input('effective_to')) && trim($this->input('effective_to')) === '') {
            $this->merge(['effective_to' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['prohibited'],
            'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'employee_ids.*' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/', 'distinct'],
            'weekdays' => ['present', 'array', 'max:7'],
            'weekdays.*' => ['integer', 'between:0,6', 'distinct'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'reason' => ['required', 'string', 'max:500'],
            'confirm_impact' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'weekdays.present' => 'Choose the weekly-off weekdays, or send an empty list for an explicit "no weekly off".',
            'weekdays.*.between' => 'A weekday must be 0 (Sunday) to 6 (Saturday).',
            'effective_to.after_or_equal' => 'The assignment must end on or after its first day.',
        ];
    }
}
