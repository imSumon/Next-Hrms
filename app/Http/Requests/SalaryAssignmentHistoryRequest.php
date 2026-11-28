<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: version history of one employee's salary assignments (query string).
 */
class SalaryAssignmentHistoryRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['employee_id'];
    }

    protected function fieldRules(): array
    {
        return ['employee_id' => ['required', 'string', self::ULID]];
    }
}
