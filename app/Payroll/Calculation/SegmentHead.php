<?php

namespace App\Payroll\Calculation;

use Brick\Math\BigDecimal;

/**
 * One salary head of the salary version that applies to a segment, with its
 * monthly amount M as an exact decimal string (at most two decimals).
 */
final class SegmentHead
{
    public readonly BigDecimal $monthlyAmount;

    public function __construct(
        public readonly string $headId,
        public readonly HeadKind $kind,
        public readonly HeadCalculation $calculation,
        string $monthlyAmount,
    ) {
        if (preg_match('/^(0|[1-9]\d{0,11})(\.\d{1,2})?$/', $monthlyAmount) !== 1) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::INVALID_AMOUNT,
                'A monthly salary-head amount must be a non-negative decimal string with at most two decimals.',
            );
        }
        if ($kind === HeadKind::Deduction && $calculation !== HeadCalculation::FixedMonthly) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::DEDUCTION_NOT_FIXED,
                'Recurring deductions are fixed monthly.',
            );
        }
        $this->monthlyAmount = BigDecimal::of($monthlyAmount);
    }
}
