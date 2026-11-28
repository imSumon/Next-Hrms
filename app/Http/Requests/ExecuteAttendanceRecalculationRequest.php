<?php

namespace App\Http\Requests;

class ExecuteAttendanceRecalculationRequest extends PreviewAttendanceRecalculationRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'preview_token' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'max:500', 'regex:/\S/u'],
        ];
    }
}
