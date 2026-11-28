<?php

namespace App\Payroll\Calculation;

use Brick\Math\BigRational;

/**
 * Per-employee result for one payroll month. Heads are in first-seen order.
 * `segments` describes the inputs only (dates, eligible and unpaid days); the
 * factors actually applied are reported per head rate group in HeadAmount.
 * Net pay, negative-net handling and payroll results belong to PAY-M3.
 */
final class PayableDayResult
{
    /**
     * @param  array<string, HeadAmount>  $heads  keyed by head id
     * @param  list<array{from: string, to: string, eligible_days: int, unpaid_days: BigRational}>  $segments
     */
    public function __construct(
        public readonly CalculationBasis $basis,
        public readonly int $monthDays,
        public readonly array $heads,
        public readonly array $segments,
    ) {}

    public function amount(string $headId): string
    {
        return (string) $this->heads[$headId]->amount;
    }
}
