<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PublishRosterEntriesRequest extends FormRequest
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
            'entry_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'entry_ids.*' => ['required', 'string', 'distinct', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
            'confirm_impact' => ['sometimes', 'boolean'],
        ];
    }
}
