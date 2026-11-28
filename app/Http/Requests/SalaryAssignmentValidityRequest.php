<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: which salary assignment version is valid on one date (query
 * string). This is assignment validity only, not employment or payroll
 * eligibility (D-2B-4).
 */
class SalaryAssignmentValidityRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['employee_id', 'date'];
    }

    protected function fieldRules(): array
    {
        return [
            'employee_id' => ['required', 'string', self::ULID],
            'date' => ['required', 'string', 'date_format:Y-m-d'],
        ];
    }
}
