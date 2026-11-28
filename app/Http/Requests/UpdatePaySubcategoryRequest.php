<?php

namespace App\Http\Requests;

/**
 * PAY-M1c-3A (D-M1c-01): rename or reorder a salary subcategory. Everything else
 * is frozen (refused here by presence, by SalaryStructureRegistry and by the
 * database trigger); unknown fields are refused without reflecting their names.
 */
class UpdatePaySubcategoryRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['name', 'display_order'];
    }

    protected function protectedFields(): array
    {
        return ['kind', 'code'];
    }

    protected function fieldRules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'display_order' => ['sometimes'],
        ];
    }
}
