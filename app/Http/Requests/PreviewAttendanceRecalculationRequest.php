<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PreviewAttendanceRecalculationRequest extends FormRequest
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
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_ids' => ['nullable', 'array', 'max:500'],
            'employee_ids.*' => ['string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.prohibited' => 'The company is taken from the signed-in company context, not from the form.',
            'to.after_or_equal' => 'The range must end on or after its first day.',
        ];
    }

    /**
     * @return list<string>|null
     */
    public function employeeIds(): ?array
    {
        $ids = $this->validated('employee_ids');

        return is_array($ids) && $ids !== [] ? array_values($ids) : null;
    }
}
