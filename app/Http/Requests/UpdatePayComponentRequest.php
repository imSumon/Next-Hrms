<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: rename or reorder a salary head. Everything else is frozen
 * (refused here, by SalaryStructureRegistry and by the database trigger).
 */
class UpdatePayComponentRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['name', 'display_order'];
    }

    protected function protectedFields(): array
    {
        return ['subcategory_id', 'code', 'kind', 'purpose', 'payroll_usage', 'calculation'];
    }

    protected function fieldRules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'display_order' => ['sometimes'],
        ];
    }
}
