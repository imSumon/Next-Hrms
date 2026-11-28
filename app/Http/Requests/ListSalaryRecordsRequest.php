<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2D-F1 (D-2D-1): the subcategory and salary head lists take no query
 * parameters; any one sent is refused instead of being silently ignored.
 */
class ListSalaryRecordsRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return [];
    }

    protected function fieldRules(): array
    {
        return [];
    }
}
