<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveRosterEntriesRequest extends FormRequest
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
            'roster_state' => ['prohibited'],
            'entries' => ['required', 'array', 'min:1', 'max:1000'],
            'entries.*.employee_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'entries.*.work_date' => ['required', 'date_format:Y-m-d'],
            'entries.*.kind' => ['required', 'string', 'in:shift,off'],
            'entries.*.shift_id' => ['nullable', 'required_if:entries.*.kind,shift', 'prohibited_if:entries.*.kind,off', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'entries.*.roster_state' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'roster_state.prohibited' => 'New roster entries are always saved as drafts. Publish them separately.',
            'entries.*.roster_state.prohibited' => 'New roster entries are always saved as drafts. Publish them separately.',
            'entries.*.shift_id.required_if' => 'A shift entry needs a shift.',
            'entries.*.shift_id.prohibited_if' => 'A day-off entry does not take a shift.',
        ];
    }
}
