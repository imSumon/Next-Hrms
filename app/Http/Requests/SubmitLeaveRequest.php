<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitLeaveRequest extends FormRequest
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
            'submitted_by_user_id' => ['prohibited'],
            'requested_days' => ['prohibited'],
            'state' => ['prohibited'],
            'leave_type_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'day_portion' => ['required', 'string', 'in:full,first_half,second_half'],
            'reason' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_id.prohibited' => 'Self-service leave is always for your own employee record.',
            'requested_days.prohibited' => 'Requested days are calculated from the working-day schedule.',
            'end_date.after_or_equal' => 'The leave must end on or after its first day.',
            'day_portion.in' => 'Choose a full day, the first half, or the second half.',
        ];
    }
}
