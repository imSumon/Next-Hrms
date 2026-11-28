<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreWeeklyOffRuleRequest extends FormRequest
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
            'weekday' => ['required', 'integer', 'between:0,6'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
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
            'weekday.between' => 'The weekday must be 0 (Sunday) to 6 (Saturday).',
            'effective_to.after_or_equal' => 'The rule must end on or after its first day.',
        ];
    }
}
