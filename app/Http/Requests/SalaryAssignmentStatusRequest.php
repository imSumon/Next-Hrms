<?php

namespace App\Http\Requests;

use App\Payroll\SalaryAssignmentStatusReport;
use Illuminate\Validation\Rule;

/**
 * PAY-M1c-3B: query parameters of the company-wide Salary Assignment Status
 * report (GET, query string only). Unknown names are refused under the fixed
 * "request" key without reflecting them (SalaryRequest). The department is
 * checked against the active company by SalaryAssignmentStatusReport.
 */
class SalaryAssignmentStatusRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['as_of', 'search', 'department_id', 'status', 'page', 'per_page'];
    }

    protected function fieldRules(): array
    {
        return [
            'as_of' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'department_id' => ['sometimes', 'nullable', 'string', self::ULID],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(SalaryAssignmentStatusReport::STATUSES)],
            // Whole numbers that fit a PHP integer; the report serves an unreachable page as an empty page.
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in(SalaryAssignmentStatusReport::PER_PAGE_OPTIONS)],
        ];
    }
}
