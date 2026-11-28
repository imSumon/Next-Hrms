<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignDefaultShiftRequest extends FormRequest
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
            'candidate_kind' => ['prohibited'],
            'roster_work_date' => ['prohibited'],
            'shift_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'employee_id.prohibited' => 'The employee is taken from the address, not from the form.',
            'candidate_kind.prohibited' => 'Only the default shift can be assigned here.',
            'roster_work_date.prohibited' => 'Roster assignments are not part of this setup.',
        ];
    }
}
