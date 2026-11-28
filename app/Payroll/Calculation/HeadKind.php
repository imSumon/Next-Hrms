<?php

namespace App\Payroll\Calculation;

/**
 * Main category of a salary head (matches `pay_components.kind`).
 */
enum HeadKind: string
{
    case Earning = 'earning';
    case Deduction = 'deduction';
}
