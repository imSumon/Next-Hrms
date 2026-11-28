<?php

namespace App\Http\Requests;

/**
 * PAY-M1b-2C: initial assignment, ordinary revision, rehire first version or
 * replacement after a void. expected_latest_version and expected_latest_state are
 * required (D-C03B): both null when the employee has no version yet, otherwise
 * the latest version and its state as the client loaded them.
 * employee_id selects the employee; it is checked against the active company by
 * SalaryAssignmentRegistry and is not part of the registry payload.
 */
class StoreSalaryAssignmentRequest extends SalaryRequest
{
    protected function allowedFields(): array
    {
        return ['employee_id', 'employment_episode_id', 'effective_from_inclusive', 'reason', 'expected_latest_version', 'expected_latest_state', 'lines'];
    }

    protected function fieldRules(): array
    {
        return [
            'employee_id' => ['required', 'string', self::ULID],
            'employment_episode_id' => ['required', 'string', self::ULID],
            'effective_from_inclusive' => ['required', 'string', 'date_format:Y-m-d'],
        ] + $this->reasonRule() + $this->expectedVersionRule() + $this->lineRules();
    }
}
