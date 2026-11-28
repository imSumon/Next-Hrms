<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePunchWindowDefaultRequest extends FormRequest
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
            'created_by_user_id' => ['prohibited'],
            'id' => ['prohibited'],
            'opens_at' => ['required', 'date_format:H:i,H:i:s'],
            'closes_at' => ['required', 'date_format:H:i,H:i:s'],
            'closes_next_day' => ['required', 'boolean'],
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
            'created_by_user_id.prohibited' => 'The author is taken from the signed-in user, not from the form.',
            'effective_to.after_or_equal' => 'The default must end on or after its first day.',
        ];
    }
}
