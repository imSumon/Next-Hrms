<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ATT-CALC-UAT-09: the company comes from the session, the employee from the
 * punch's identity, and the candidate dates are computed by the server.
 */
class StorePunchAttributionRequest extends FormRequest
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
            'employee_id' => ['prohibited'],
            'earlier_work_date' => ['prohibited'],
            'later_work_date' => ['prohibited'],
            'state' => ['prohibited'],
            'punch_event_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'selected_work_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500', 'regex:/\S/u'],
            'evidence' => ['required', 'string', 'max:2000', 'regex:/\S/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'employee_id.prohibited' => 'The employee is taken from the punch card mapping, not from the form.',
            'earlier_work_date.prohibited' => 'The candidate dates are computed from the schedule, not from the form.',
            'later_work_date.prohibited' => 'The candidate dates are computed from the schedule, not from the form.',
            'state.prohibited' => 'A new attribution is always submitted for independent review.',
        ];
    }
}
