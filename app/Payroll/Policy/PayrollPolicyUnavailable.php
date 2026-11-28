<?php

namespace App\Payroll\Policy;

use RuntimeException;

/**
 * No published payroll policy applies to the requested month (U11). Payroll
 * calculation must stop; no default settings are ever substituted.
 */
class PayrollPolicyUnavailable extends RuntimeException
{
    public const NO_PUBLISHED_POLICY = 'no_published_policy';

    public function __construct(public readonly string $reason = self::NO_PUBLISHED_POLICY)
    {
        parent::__construct('No published payroll policy applies to this payroll month.');
    }
}
