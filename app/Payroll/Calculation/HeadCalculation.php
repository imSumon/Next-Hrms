<?php

namespace App\Payroll\Calculation;

/**
 * How a salary head is calculated (matches `pay_components.calculation`).
 * Deductions are always fixed monthly (PAY-Q7).
 */
enum HeadCalculation: string
{
    /** Amount = M × E ÷ D; unpaid attendance is ignored, employment eligibility is respected. */
    case FixedMonthly = 'fixed_monthly';

    /** Amount follows the company basis (calendar days or F3) and reduces for unpaid days. */
    case ProratedByPayableDays = 'prorated_by_payable_days';
}
