<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetEmployeeDepartmentRequest extends FormRequest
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
            'department_id' => ['present', 'nullable', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
        ];
    }
}
