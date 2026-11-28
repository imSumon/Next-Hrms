<?php

namespace App\Http\Requests;

class StoreLocationNodeRequest extends StoreOrganizationMasterRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'branch_id' => ['required', 'string', 'regex:/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'branch_id.required' => 'Choose an active branch of the active company.',
            'branch_id.regex' => 'Choose an active branch of the active company.',
        ];
    }
}
