<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: create a salary subcategory. The code pattern, kind list and
 * uniqueness are enforced by SalaryStructureRegistry and the database.
 */
class StorePaySubcategoryRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['kind', 'code', 'name', 'display_order'];
    }

    protected function fieldRules(): array
    {
        return [
            'kind' => ['required', 'string'],
            'code' => ['required', 'string'],
            'name' => ['required', 'string', 'max:120'],
            'display_order' => ['sometimes'],
        ];
    }
}
