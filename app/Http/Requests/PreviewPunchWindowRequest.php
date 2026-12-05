<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * ATT-WINDOW-02B-2: Attendance Punch Time Range preview. The company comes
 * from the signed-in company context; the preview is not employee-specific.
 */
class PreviewPunchWindowRequest extends FormRequest
{
    private const ULID = 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/';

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
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'string', self::ULID, 'required_without:shift_version_id', 'prohibits:shift_version_id'],
            'shift_version_id' => ['nullable', 'string', self::ULID, 'required_without:shift_id'],
            'previous_shift_id' => ['nullable', 'string', self::ULID],
            'next_shift_id' => ['nullable', 'string', self::ULID],
            'shift_two_days_before_id' => ['nullable', 'string', self::ULID],
            'shift_two_days_after_id' => ['nullable', 'string', self::ULID],
            'proposed_company_default' => ['nullable', 'filled', 'array:accept_punches_from,accept_punches_until,until_next_day,applicable_from_date,applicable_until_date'],
            'proposed_company_default.accept_punches_from' => ['required_with:proposed_company_default', 'date_format:H:i,H:i:s'],
            'proposed_company_default.accept_punches_until' => ['required_with:proposed_company_default', 'date_format:H:i,H:i:s'],
            'proposed_company_default.until_next_day' => ['required_with:proposed_company_default', 'boolean'],
            'proposed_company_default.applicable_from_date' => ['required_with:proposed_company_default', 'date_format:Y-m-d'],
            'proposed_company_default.applicable_until_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:proposed_company_default.applicable_from_date'],
            'proposed_shift_specific_punch_time' => ['nullable', 'filled', 'array:minutes_before_start,minutes_after_end,applicable_from_date,applicable_until_date'],
            'proposed_shift_specific_punch_time.minutes_before_start' => ['exclude_without:proposed_shift_specific_punch_time', 'nullable', 'integer', 'min:0', 'max:1439', 'required_without:proposed_shift_specific_punch_time.minutes_after_end'],
            'proposed_shift_specific_punch_time.minutes_after_end' => ['nullable', 'integer', 'min:0', 'max:1439'],
            'proposed_shift_specific_punch_time.applicable_from_date' => ['required_with:proposed_shift_specific_punch_time', 'date_format:Y-m-d'],
            'proposed_shift_specific_punch_time.applicable_until_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:proposed_shift_specific_punch_time.applicable_from_date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'employee_id.prohibited' => 'This preview is for a shift, not for an employee.',
            'shift_id.required_without' => 'Choose a shift or a shift version.',
            'shift_version_id.required_without' => 'Choose a shift or a shift version.',
            'shift_id.prohibits' => 'Choose either a shift or a shift version, not both.',
            'proposed_shift_specific_punch_time.minutes_before_start.required_without' => 'Enter minutes before the shift start, minutes after the shift end, or both.',
        ];
    }
}
