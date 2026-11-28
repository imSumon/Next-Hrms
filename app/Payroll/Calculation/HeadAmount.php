<?php

namespace App\Payroll\Calculation;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The calculated amount of one salary head for the month: the exact sum of
 * its rate-group contributions, and that sum rounded once, half-up, to 2 decimals.
 *
 * Each group combines every segment where the head had the same monthly
 * amount; `applied_factor` is the factor actually used for that group.
 */
final class HeadAmount
{
    /**
     * @param  list<array{monthly_amount: BigDecimal, eligible_days: int, unpaid_days: BigRational, applied_factor: BigRational, exact: BigRational, segments: list<int>}>  $groups
     */
    public function __construct(
        public readonly string $headId,
        public readonly HeadKind $kind,
        public readonly HeadCalculation $calculation,
        public readonly BigRational $exact,
        public readonly BigDecimal $amount,
        public readonly array $groups = [],
    ) {}
}
