<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C (D-2B-2): explicit, exact restoration of the immediately preceding
 * non-voided version after the latest version was voided. The restoration
 * source is required; the registry checks that the lines match it exactly.
 */
class ReactivateSalaryAssignmentRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['employee_id', 'restore_from_assignment_id', 'effective_from_inclusive', 'reason', 'expected_latest_version', 'expected_latest_state', 'lines'];
    }

    protected function fieldRules(): array
    {
        return [
            'employee_id' => ['required', 'string', self::ULID],
            'restore_from_assignment_id' => ['required', 'string', self::ULID],
            'effective_from_inclusive' => ['required', 'string', 'date_format:Y-m-d'],
        ] + $this->reasonRule() + $this->expectedVersionRule() + $this->lineRules();
    }
}
