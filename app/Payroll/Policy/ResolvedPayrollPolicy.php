<?php

namespace App\Payroll\Policy;

use App\Payroll\Calculation\CalculationBasis;

/**
 * The published payroll policy version that applies to one whole calendar month.
 */
final class ResolvedPayrollPolicy
{
    public function __construct(
        public readonly string $versionId,
        public readonly int $versionNumber,
        public readonly string $effectiveFrom,
        public readonly CalculationBasis $basis,
        public readonly bool $roundNetToWholeTaka,
    ) {}
}
