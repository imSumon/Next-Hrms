<?php

namespace App\Payroll\Calculation;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * PAY-M2A-S1 / S1-F1: database-independent payable-day and proration engine for
 * one employee and one calendar month (decision document, sections 28 and 28.8).
 *
 * Every head is calculated per rate group: all segments (salary versions and
 * employment episodes) where the head has the same numeric monthly amount M are
 * combined, so E and U below are group totals. With D = calendar days in the
 * month and P = E − U:
 * - prorated earning, Actual Calendar Days:    M × P ÷ D
 * - prorated earning, Fixed 30 Days (F5):      M × min(E ÷ D, P ÷ min(D, 30))
 * - fixed-monthly earning:                     M × E ÷ D
 * - recurring deduction:                       M × E ÷ D
 *
 * Calendar days, fixed-monthly heads and deductions are linear, so grouping
 * gives exactly the per-segment result; F5 is not linear in 31-day months, and
 * grouping keeps equivalent partitions of the same rate from changing it.
 * Arithmetic is exact (BigRational); each head's group contributions are summed
 * exactly and the total is rounded once, half-up, to 2 decimals.
 */
final class PayableDayCalculator
{
    /**
     * @param  list<SalarySegment>  $segments  the employee's eligible segments in the month (none = no eligible days)
     */
    public function calculate(PayrollMonth $month, CalculationBasis $basis, array $segments): PayableDayResult
    {
        $this->assertCoverage($month, $segments);
        $days = BigRational::of($month->days);
        /** @var array<string, array{kind: HeadKind, calculation: HeadCalculation, groups: array<string, array{monthly_amount: BigDecimal, eligible_days: int, unpaid_half_units: int, segments: list<int>}>}> $heads */
        $heads = [];
        $breakdown = [];
        foreach ($segments as $index => $segment) {
            $this->assertResolved($segment);
            foreach ($segment->heads as $head) {
                if (isset($heads[$head->headId]) && ($heads[$head->headId]['kind'] !== $head->kind || $heads[$head->headId]['calculation'] !== $head->calculation)) {
                    throw new PayableDayCalculationException(
                        PayableDayCalculationException::INCONSISTENT_HEAD,
                        'A salary head has a different category or calculation in another segment.',
                    );
                }
                $heads[$head->headId] ??= ['kind' => $head->kind, 'calculation' => $head->calculation, 'groups' => []];
                // Amounts carry at most two decimals, so scale 2 identifies numerically equal amounts ("30000" = "30000.00").
                $rateKey = (string) $head->monthlyAmount->toScale(2);
                $group = $heads[$head->headId]['groups'][$rateKey] ?? ['monthly_amount' => $head->monthlyAmount->toScale(2), 'eligible_days' => 0, 'unpaid_half_units' => 0, 'segments' => []];
                $group['eligible_days'] += $segment->eligibleDays;
                $group['unpaid_half_units'] += $segment->unpaidHalfUnits;
                $group['segments'][] = $index;
                $heads[$head->headId]['groups'][$rateKey] = $group;
            }
            $breakdown[] = [
                'from' => $segment->from->format('Y-m-d'),
                'to' => $segment->to->format('Y-m-d'),
                'eligible_days' => $segment->eligibleDays,
                'unpaid_days' => BigRational::of($segment->unpaidHalfUnits.'/2'),
            ];
        }

        $amounts = [];
        foreach ($heads as $headId => $head) {
            $total = BigRational::zero();
            $groups = [];
            foreach ($head['groups'] as $group) {
                $eligible = BigRational::of($group['eligible_days']);
                $unpaid = BigRational::of($group['unpaid_half_units'].'/2');
                $factor = $head['calculation'] === HeadCalculation::ProratedByPayableDays
                    ? $this->payableFactor($basis, $eligible, $unpaid, $days, $month->days)
                    : $eligible->dividedBy($days);
                $exact = BigRational::of($group['monthly_amount'])->multipliedBy($factor);
                $total = $total->plus($exact);
                $groups[] = [
                    'monthly_amount' => $group['monthly_amount'],
                    'eligible_days' => $group['eligible_days'],
                    'unpaid_days' => $unpaid,
                    'applied_factor' => $factor,
                    'exact' => $exact,
                    'segments' => $group['segments'],
                ];
            }
            $amounts[$headId] = new HeadAmount((string) $headId, $head['kind'], $head['calculation'], $total, $total->toScale(2, RoundingMode::HalfUp), $groups);
        }

        return new PayableDayResult($basis, $month->days, $amounts, $breakdown);
    }

    /**
     * U10: the optional whole-taka net rounding, as a separate adjustment line
     * (rounded net − net, half-up). Net pay itself is computed in PAY-M3.
     */
    public function wholeTakaAdjustment(string $net): BigDecimal
    {
        if (preg_match('/^-?(0|[1-9]\d{0,13})(\.\d{1,2})?$/', $net) !== 1) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::INVALID_AMOUNT,
                'A net amount must be a decimal string with at most two decimals.',
            );
        }
        $value = BigDecimal::of($net);

        return $value->toScale(0, RoundingMode::HalfUp)->toScale(2)->minus($value);
    }

    /**
     * The applied factor for a prorated earning, from a rate group's totals.
     */
    private function payableFactor(CalculationBasis $basis, BigRational $eligible, BigRational $unpaid, BigRational $days, int $monthDays): BigRational
    {
        $payable = $eligible->minus($unpaid);

        return match ($basis) {
            CalculationBasis::CalendarDays => $payable->dividedBy($days),
            CalculationBasis::Fixed30 => BigRational::min($eligible->dividedBy($days), $payable->dividedBy(min($monthDays, 30))),
        };
    }

    /**
     * @param  list<SalarySegment>  $segments
     */
    private function assertCoverage(PayrollMonth $month, array $segments): void
    {
        $sorted = $segments;
        usort($sorted, fn (SalarySegment $a, SalarySegment $b): int => $a->from <=> $b->from);
        $previous = null;
        foreach ($sorted as $segment) {
            if (! $month->contains($segment->from) || ! $month->contains($segment->to)) {
                throw new PayableDayCalculationException(
                    PayableDayCalculationException::SEGMENT_OUTSIDE_MONTH,
                    'A salary segment lies outside the payroll month.',
                );
            }
            if ($previous !== null && $segment->from <= $previous->to) {
                throw new PayableDayCalculationException(
                    PayableDayCalculationException::OVERLAPPING_SEGMENTS,
                    'Salary segments overlap, so some days would be paid twice.',
                );
            }
            $previous = $segment;
        }
    }

    private function assertResolved(SalarySegment $segment): void
    {
        $checks = [
            [$segment->unresolvedAttendanceDays, PayableDayCalculationException::UNRESOLVED_ATTENDANCE, 'Some attendance days still need an HR decision.'],
            [$segment->missingAttendanceDays, PayableDayCalculationException::MISSING_ATTENDANCE, 'Some employment-eligible days have no finalized attendance.'],
            [$segment->unconfirmedLeaveHalfUnits, PayableDayCalculationException::UNCONFIRMED_LEAVE, 'Some leave has a leave type without a confirmed payment treatment.'],
        ];
        foreach ($checks as [$count, $reason, $message]) {
            if ($count > 0) {
                throw new PayableDayCalculationException($reason, $message);
            }
        }
    }
}
