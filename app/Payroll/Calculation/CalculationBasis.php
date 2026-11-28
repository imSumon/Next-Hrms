<?php

namespace App\Payroll\Calculation;

/**
 * PAY-M2A (PAY-Q2, Section 28.8): the company-selected proration basis.
 * Exactly two bases exist; Actual Calendar Days is the default for new policy drafts.
 */
enum CalculationBasis: string
{
    /** Actual Calendar Days: prorated earning = M × P ÷ D. */
    case CalendarDays = 'calendar_days';

    /** Fixed 30 Days, payable basis (F5): prorated earning = M × min(E ÷ D, P ÷ min(D, 30)), per rate group. */
    case Fixed30 = 'fixed_30';
}
