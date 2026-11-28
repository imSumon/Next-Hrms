<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: void the latest non-voided version. Never reopens a predecessor.
 */
class VoidSalaryAssignmentRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['reason', 'expected_latest_version', 'expected_latest_state'];
    }

    protected function fieldRules(): array
    {
        return $this->reasonRule() + $this->expectedVersionRule();
    }
}
