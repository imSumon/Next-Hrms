<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreShiftVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['effective_to', 'punch_before_start_minutes', 'punch_after_end_minutes', 'half_split_minutes'] as $field) {
            if ($this->exists($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['prohibited'],
            'shift_id' => ['prohibited'],
            'id' => ['prohibited'],
            'start_time' => ['required', 'date_format:H:i,H:i:s'],
            'end_time' => ['required', 'date_format:H:i,H:i:s'],
            'crosses_midnight' => ['required', 'boolean'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'punch_before_start_minutes' => ['nullable', 'integer', 'min:0', 'max:1439'],
            'punch_after_end_minutes' => ['nullable', 'integer', 'min:0', 'max:1439'],
            'half_split_minutes' => ['nullable', 'integer', 'min:1', 'max:1439'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'shift_id.prohibited' => 'The shift is taken from the address, not from the form.',
            'effective_to.after_or_equal' => 'The version must end on or after its first day.',
        ];
    }
}
