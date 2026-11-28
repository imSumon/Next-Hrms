<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DecideLeaveRequest extends FormRequest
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
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'note' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'approval_level' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'approval_level.prohibited' => 'The approval level is the next pending step.',
        ];
    }
}
