<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: create a salary head. Kind and payroll usage are derived from the
 * system-defined purpose by SalaryStructureRegistry and cannot be sent.
 */
class StorePayComponentRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['subcategory_id', 'code', 'name', 'purpose', 'calculation', 'display_order'];
    }

    protected function protectedFields(): array
    {
        return ['kind', 'payroll_usage'];
    }

    protected function fieldRules(): array
    {
        return [
            'subcategory_id' => ['required', 'string', self::ULID],
            'code' => ['required', 'string'],
            'name' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'string'],
            'calculation' => ['sometimes', 'string'],
            'display_order' => ['sometimes'],
        ];
    }
}
