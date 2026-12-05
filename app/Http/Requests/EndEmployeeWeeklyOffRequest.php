<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EndEmployeeWeeklyOffRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:500'],
            'confirm_impact' => ['sometimes', 'boolean'],
        ];
    }
}
