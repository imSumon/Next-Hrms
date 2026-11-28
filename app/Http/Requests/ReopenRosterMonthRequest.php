<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReopenRosterMonthRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:500', 'regex:/\S/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Reopening a locked roster month needs a reason.',
            'reason.regex' => 'Reopening a locked roster month needs a reason.',
        ];
    }
}
