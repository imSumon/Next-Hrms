<?php

namespace App\Payroll\Policy;

use App\Models\PayrollPolicyVersion;
use App\Payroll\Calculation\CalculationBasis;
use App\Payroll\Calculation\PayrollMonth;
use Illuminate\Support\Facades\DB;

/**
 * PAY-M2A-S2 (U3, U11): selects the payroll policy for one whole calendar
 * month: the latest published, non-withdrawn version whose effective month is
 * on or before the month's first day. Drafts and withdrawn versions are never
 * selected, and no default is substituted.
 *
 * Called inside a transaction (as PAY-M3 calculation must), it takes the
 * shared policy lock, so a concurrent publication or withdrawal for the same
 * company waits until that transaction ends.
 */
class PayrollPolicyResolver
{
    /**
     * @throws PayrollPolicyUnavailable
     */
    public function resolve(string $companyId, PayrollMonth $month): ResolvedPayrollPolicy
    {
        if (DB::transactionLevel() > 0) {
            PayrollPolicyLock::shared($companyId);
        }
        $version = PayrollPolicyVersion::query()
            ->where('company_id', $companyId)
            ->where('state', PayrollPolicyVersion::STATE_PUBLISHED)
            ->whereDate('effective_from', '<=', $month->start->format('Y-m-d'))
            ->orderByDesc('effective_from')
            ->first();
        if (! $version instanceof PayrollPolicyVersion) {
            throw new PayrollPolicyUnavailable;
        }

        return new ResolvedPayrollPolicy(
            (string) $version->id,
            (int) $version->version_number,
            $version->effective_from->format('Y-m-d'),
            CalculationBasis::from((string) $version->calculation_basis),
            (bool) $version->round_net_to_whole_taka,
        );
    }
}
