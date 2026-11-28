<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EndShiftAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['prohibited'],
            'effective_to' => ['required', 'date_format:Y-m-d'],
            'confirm_impact' => ['sometimes', 'boolean'],
        ];
    }
}
