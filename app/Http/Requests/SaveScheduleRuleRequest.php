<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveScheduleRuleRequest extends FormRequest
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
            'shift_winner' => ['required', 'string', 'in:default,roster,hybrid'],
            'employee_future_roster_visible' => ['required', 'boolean'],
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
            'shift_winner.in' => 'The shift rule must be default, roster or hybrid.',
        ];
    }
}
