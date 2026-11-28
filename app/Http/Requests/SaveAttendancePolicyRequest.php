<?php

namespace App\Http\Requests;

use App\Models\AttendancePolicy;
use Illuminate\Foundation\Http\FormRequest;

class SaveAttendancePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['timezone', 'late_measured_from', 'present_status_code', 'incomplete_status_code', 'grace_seconds', 'early_threshold_seconds', 'holiday_status_code', 'holiday_attended_status_code'] as $field) {
            if ($this->exists($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' ? null : $value]);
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
            'id' => ['prohibited'],
            'shift_winner' => ['prohibited'],
            'punch_selection' => ['prohibited'],
            'correction_fields' => ['prohibited'],
            'timezone' => ['required', 'string', 'timezone:all'],
            'grace_seconds' => ['nullable', 'integer', 'min:0', 'max:86400', 'required_with:late_measured_from'],
            'late_measured_from' => ['nullable', 'string', 'in:shift_start,grace_end', 'required_with:grace_seconds'],
            'early_threshold_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'present_status_code' => ['nullable', 'string', 'max:40'],
            'incomplete_status_code' => ['nullable', 'string', 'max:40'],
            'holiday_status_code' => ['nullable', 'string', 'max:40', 'required_with:holiday_attended_status_code'],
            'holiday_attended_status_code' => ['nullable', 'string', 'max:40'],
            // ATT-CALC-LOGIC-03 (D5): optional; when omitted the stored value is kept. Never null.
            'single_punch_rule' => ['sometimes', 'string', 'in:'.implode(',', AttendancePolicy::SINGLE_PUNCH_RULES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'shift_winner.prohibited' => 'The shift rule is not part of this setup. New policies use the default shift.',
            'punch_selection.prohibited' => 'Punch selection is not part of this setup.',
            'correction_fields.prohibited' => 'Correction fields are not part of this setup.',
            'grace_seconds.required_with' => 'Grace and the late measurement basis are set together.',
            'late_measured_from.required_with' => 'Grace and the late measurement basis are set together.',
            'holiday_status_code.required_with' => 'Set the holiday status code before the holiday-attended status code.',
            'single_punch_rule.in' => 'The single-punch rule must be treat_as_in or by_shift_position.',
            'single_punch_rule.string' => 'The single-punch rule must be treat_as_in or by_shift_position.',
        ];
    }
}
