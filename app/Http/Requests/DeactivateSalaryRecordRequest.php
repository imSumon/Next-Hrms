<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: one-way deactivation of a salary subcategory or salary head; a reason is required.
 */
class DeactivateSalaryRecordRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['reason'];
    }

    protected function fieldRules(): array
    {
        return $this->reasonRule();
    }
}
