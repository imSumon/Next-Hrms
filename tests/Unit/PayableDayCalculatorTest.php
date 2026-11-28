<?php

namespace Tests\Unit;

use App\Payroll\Calculation\CalculationBasis;
use App\Payroll\Calculation\HeadCalculation;
use App\Payroll\Calculation\HeadKind;
use App\Payroll\Calculation\PayableDayCalculationException;
use App\Payroll\Calculation\PayableDayCalculator;
use App\Payroll\Calculation\PayrollMonth;
use App\Payroll\Calculation\SalarySegment;
use App\Payroll\Calculation\SegmentHead;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\TestCase;

/**
 * PAY-M2A-S1 / S1-F1: database-independent tests of the approved payable-day
 * formulas (decision document, sections 28 and 28.8): Actual Calendar Days and
 * Fixed 30 Days payable basis (F5) with per-head, same-rate grouping. Examples
 * are checked against the literal amount, the calculator, and an independent
 * bcmath evaluation of the formula on grouped totals.
 */
class PayableDayCalculatorTest extends TestCase
{
    private const CAL = CalculationBasis::CalendarDays;

    private const F30 = CalculationBasis::Fixed30;

    private function calc(): PayableDayCalculator
    {
        return new PayableDayCalculator;
    }

    private function prorated(string $amount, string $id = 'basic'): SegmentHead
    {
        return new SegmentHead($id, HeadKind::Earning, HeadCalculation::ProratedByPayableDays, $amount);
    }

    private function fixed(string $amount, string $id = 'allowance'): SegmentHead
    {
        return new SegmentHead($id, HeadKind::Earning, HeadCalculation::FixedMonthly, $amount);
    }

    private function deduction(string $amount, string $id = 'deduction'): SegmentHead
    {
        return new SegmentHead($id, HeadKind::Deduction, HeadCalculation::FixedMonthly, $amount);
    }

    private function month(string $yearMonth): PayrollMonth
    {
        $start = $yearMonth.'-01';

        return PayrollMonth::fromPeriod($start, (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d'));
    }

    private function full(string $yearMonth, array $heads, int $unpaidHalfUnits = 0): SalarySegment
    {
        $month = $this->month($yearMonth);

        return new SalarySegment($month->start->format('Y-m-d'), $month->end->format('Y-m-d'), $heads, $unpaidHalfUnits);
    }

    /**
     * Independent check with bcmath (scale 30): the approved formula applied to
     * one rate group's totals E and U, rounded half-up to 2 decimals.
     */
    private function independent(string $m, int $d, CalculationBasis $basis, int $e, string $u, bool $prorated = true): string
    {
        $p = bcsub((string) $e, $u, 30);
        if (! $prorated) {
            $factor = bcdiv((string) $e, (string) $d, 30);
        } elseif ($basis === CalculationBasis::CalendarDays) {
            $factor = bcdiv($p, (string) $d, 30);
        } else {
            $employment = bcdiv((string) $e, (string) $d, 30);
            $payable = bcdiv($p, (string) min($d, 30), 30);
            $factor = bccomp($payable, $employment, 30) < 0 ? $payable : $employment;
        }

        return bcadd(bcmul($m, $factor, 30), '0.005', 2);
    }

    private function assertAmount(string $expected, string $actual, string $independent, string $label): void
    {
        $this->assertSame($expected, $actual, $label.' (calculator)');
        $this->assertSame($expected, $independent, $label.' (independent formula check)');
    }

    public function test_full_month_pays_the_monthly_amount_in_all_four_month_lengths_under_both_bases(): void
    {
        foreach (['2026-02' => 28, '2028-02' => 29, '2026-04' => 30, '2026-03' => 31] as $ym => $days) {
            $this->assertSame($days, $this->month($ym)->days);
            foreach ([self::CAL, self::F30] as $basis) {
                $result = $this->calc()->calculate($this->month($ym), $basis, [$this->full($ym, [$this->prorated('30000.00'), $this->fixed('5000.00'), $this->deduction('1000.00')])]);
                $this->assertSame('30000.00', $result->amount('basic'), $ym.' '.$basis->value);
                $this->assertSame('5000.00', $result->amount('allowance'));
                $this->assertSame('1000.00', $result->amount('deduction'));
            }
        }
    }

    /**
     * The 12 approved examples (Section 28.8): Actual Calendar Days and F5.
     */
    public function test_the_twelve_approved_examples(): void
    {
        $cases = [
            // label, month, D, segments [from, to, unpaid half units], M, calendar, F5
            ['1 full Feb (28)', '2026-02', 28, [['2026-02-01', '2026-02-28', 0]], '30000.00', '30000.00', '30000.00'],
            ['2 full Feb (29)', '2028-02', 29, [['2028-02-01', '2028-02-29', 0]], '30000.00', '30000.00', '30000.00'],
            ['3 31-day month, 2 unpaid days', '2026-03', 31, [['2026-03-01', '2026-03-31', 4]], '30000.00', '28064.52', '29000.00'],
            ['4 Feb (28), 2 unpaid days', '2026-02', 28, [['2026-02-01', '2026-02-28', 4]], '30000.00', '27857.14', '27857.14'],
            ['5 30-day month, joins on the 16th', '2026-04', 30, [['2026-04-16', '2026-04-30', 0]], '30000.00', '15000.00', '15000.00'],
            ['6 leaves on the 10th, 1 unpaid day', '2026-03', 31, [['2026-03-01', '2026-03-10', 2]], '30000.00', '8709.68', '9000.00'],
            ['7 31-day month, half unpaid day', '2026-03', 31, [['2026-03-01', '2026-03-31', 1]], '30000.00', '29516.13', '30000.00'],
            ['8 prorated basic, joins on the 11th, 2 unpaid days', '2026-03', 31, [['2026-03-11', '2026-03-31', 4]], '25000.00', '15322.58', '15833.33'],
            ['10 rejoin, days 1-5 and 21-31', '2026-03', 31, [['2026-03-01', '2026-03-05', 0], ['2026-03-21', '2026-03-31', 0]], '30000.00', '15483.87', '15483.87'],
            ['12 31-day month, 30 unpaid days', '2026-03', 31, [['2026-03-01', '2026-03-31', 60]], '30000.00', '967.74', '1000.00'],
        ];
        foreach ($cases as [$label, $ym, $d, $segments, $m, $calendar, $f5]) {
            $input = array_map(fn (array $s): SalarySegment => new SalarySegment($s[0], $s[1], [$this->prorated($m)], $s[2]), $segments);
            $e = array_sum(array_map(fn (SalarySegment $s): int => $s->eligibleDays, $input));
            $u = bcdiv((string) array_sum(array_map(fn (SalarySegment $s): int => $s->unpaidHalfUnits, $input)), '2', 1);
            foreach ([[self::CAL, $calendar], [self::F30, $f5]] as [$basis, $expected]) {
                $result = $this->calc()->calculate($this->month($ym), $basis, $input);
                $this->assertAmount($expected, $result->amount('basic'), $this->independent($m, $d, $basis, $e, $u), $label.' '.$basis->value);
            }
        }

        // 8: the fixed-monthly allowance ignores the 2 unpaid days under both bases.
        foreach ([self::CAL, self::F30] as $basis) {
            $result = $this->calc()->calculate($this->month('2026-03'), $basis, [new SalarySegment('2026-03-11', '2026-03-31', [$this->prorated('25000.00'), $this->fixed('5000.00')], 4)]);
            $this->assertAmount('3387.10', $result->amount('allowance'), $this->independent('5000.00', 31, $basis, 21, '2', false), '8 allowance '.$basis->value);
        }

        // 9: two salary versions in a 30-day month (v1 20,000 days 1-15; v2 26,000 days 16-30, 1 unpaid day).
        foreach ([self::CAL, self::F30] as $basis) {
            $result = $this->calc()->calculate($this->month('2026-04'), $basis, [
                new SalarySegment('2026-04-01', '2026-04-15', [$this->prorated('20000.00')]),
                new SalarySegment('2026-04-16', '2026-04-30', [$this->prorated('26000.00')], 2),
            ]);
            $this->assertSame('22133.33', $result->amount('basic'), '9 '.$basis->value);
            $this->assertCount(2, $result->heads['basic']->groups, 'different rates stay separate groups');
            $this->assertSame(0, $result->heads['basic']->exact->compareTo('66400/3'));
        }

        // 11: a 1,000 recurring deduction, joining on the 16th of a 30-day month.
        foreach ([self::CAL, self::F30] as $basis) {
            $result = $this->calc()->calculate($this->month('2026-04'), $basis, [new SalarySegment('2026-04-16', '2026-04-30', [$this->prorated('30000.00'), $this->deduction('1000.00')], 2)]);
            $this->assertAmount('500.00', $result->amount('deduction'), $this->independent('1000.00', 30, $basis, 15, '1', false), '11 '.$basis->value);
        }
    }

    public function test_boundary_cases_in_every_month_length(): void
    {
        $expected = [
            // month => [all unpaid, 1 payable, half payable, 1 unpaid, half unpaid] as [calendar, F5]
            '2026-02' => [['0.00', '0.00'], ['1071.43', '1071.43'], ['535.71', '535.71'], ['28928.57', '28928.57'], ['29464.29', '29464.29']],
            '2028-02' => [['0.00', '0.00'], ['1034.48', '1034.48'], ['517.24', '517.24'], ['28965.52', '28965.52'], ['29482.76', '29482.76']],
            '2026-04' => [['0.00', '0.00'], ['1000.00', '1000.00'], ['500.00', '500.00'], ['29000.00', '29000.00'], ['29500.00', '29500.00']],
            '2026-03' => [['0.00', '0.00'], ['967.74', '1000.00'], ['483.87', '500.00'], ['29032.26', '30000.00'], ['29516.13', '30000.00']],
        ];
        foreach ($expected as $ym => $rows) {
            $d = $this->month($ym)->days;
            foreach ([2 * $d, 2 * $d - 2, 2 * $d - 1, 2, 1] as $i => $halfUnits) {
                foreach ([self::CAL, self::F30] as $b => $basis) {
                    $result = $this->calc()->calculate($this->month($ym), $basis, [$this->full($ym, [$this->prorated('30000.00')], $halfUnits)]);
                    $this->assertSame($rows[$i][$b], $result->amount('basic'), $ym.' case '.$i.' '.$basis->value);
                }
            }
            // Joining on the final day: one eligible, paid day.
            $last = $this->month($ym)->end->format('Y-m-d');
            foreach ([self::CAL, self::F30] as $basis) {
                $result = $this->calc()->calculate($this->month($ym), $basis, [new SalarySegment($last, $last, [$this->prorated('30000.00')])]);
                $this->assertSame((string) BigRational::of('30000/'.$d)->toScale(2, RoundingMode::HalfUp), $result->amount('basic'), $ym.' joins last day');
            }
        }
        // Entirely unpaid February: zero under both bases (the earlier F3 gap G1 is closed).
        $this->assertSame('0.00', $this->calc()->calculate($this->month('2026-02'), self::F30, [$this->full('2026-02', [$this->prorated('30000.00')], 56)])->amount('basic'));
    }

    /**
     * Compact exhaustive check: every month length, every eligible-day count E
     * and every unpaid half-day count, for one segment of a 30,000 prorated head.
     */
    public function test_exhaustive_consistency_for_every_month_length_eligible_days_and_unpaid_half_days(): void
    {
        $violations = [];
        $absorbed = [];
        foreach (['2026-02', '2028-02', '2026-04', '2026-03'] as $ym) {
            $month = $this->month($ym);
            $d = $month->days;
            for ($e = 1; $e <= $d; $e++) {
                $to = $month->start->modify('+'.($e - 1).' days')->format('Y-m-d');
                $previous = [];
                for ($k = 0; $k <= 2 * $e; $k++) {
                    foreach ([self::CAL, self::F30] as $basis) {
                        $exact = $this->calc()->calculate($month, $basis, [new SalarySegment($month->start->format('Y-m-d'), $to, [$this->prorated('30000.00')], $k)])->heads['basic']->exact;
                        $formula = $basis === self::CAL
                            ? BigRational::of((30000 * (2 * $e - $k)).'/'.(2 * $d))
                            : BigRational::min(BigRational::of((30000 * $e).'/'.$d), BigRational::of((30000 * (2 * $e - $k)).'/'.(2 * min($d, 30))));
                        $tag = $ym.' E='.$e.' U='.($k / 2).' '.$basis->value;
                        if (! $exact->isEqualTo($formula)) {
                            $violations[] = 'formula '.$tag;
                        }
                        if ($exact->isGreaterThan(BigRational::of((30000 * $e).'/'.$d))) {
                            $violations[] = 'cap '.$tag;
                        }
                        if ($k === 2 * $e && ! $exact->isZero()) {
                            $violations[] = 'zero '.$tag;
                        }
                        if ($k < 2 * $e && ! $exact->isPositive()) {
                            $violations[] = 'positive '.$tag;
                        }
                        if ($e === $d && $k === 0 && ! $exact->isEqualTo(30000)) {
                            $violations[] = 'full '.$tag;
                        }
                        if (isset($previous[$basis->value])) {
                            if ($exact->isGreaterThan($previous[$basis->value])) {
                                $violations[] = 'increase '.$tag;
                            }
                            if ($exact->isEqualTo($previous[$basis->value])) {
                                if ($basis === self::CAL) {
                                    $violations[] = 'calendar not strictly reduced '.$tag;
                                } else {
                                    $absorbed[] = [$d, $e, $k];
                                }
                            }
                        }
                        $previous[$basis->value] = $exact;
                    }
                }
            }
        }
        $this->assertSame([], $violations);
        // F5 absorbs unpaid half days only in 31-day months, only at the start, and never more than one day per E.
        foreach ($absorbed as [$d, $e, $k]) {
            $this->assertSame(31, $d);
            $this->assertLessThanOrEqual(2, $k);
            $this->assertTrue($k / 2 <= $e / 31, 'absorbed unpaid days stay within E ÷ 31');
        }
        $this->assertCount(17, $absorbed);
    }

    public function test_same_rate_grouping_across_versions_and_episodes_and_equivalent_amounts(): void
    {
        $month = $this->month('2026-03');
        $whole = $this->calc()->calculate($month, self::F30, [$this->full('2026-03', [$this->prorated('30000.00')], 2)]);
        $this->assertSame('30000.00', $whole->amount('basic'));

        // The same rate split by a salary version boundary at day 15, written as "30000" and "30000.00".
        $split = $this->calc()->calculate($month, self::F30, [
            new SalarySegment('2026-03-01', '2026-03-15', [$this->prorated('30000'), $this->fixed('5000.00')], 2),
            new SalarySegment('2026-03-16', '2026-03-31', [$this->prorated('30000.00'), $this->fixed('5000.0')]),
        ]);
        $this->assertSame('30000.00', $split->amount('basic'), 'equivalent partition does not change the result');
        $this->assertTrue($split->heads['basic']->exact->isEqualTo($whole->heads['basic']->exact));
        $this->assertCount(1, $split->heads['basic']->groups);
        $group = $split->heads['basic']->groups[0];
        $this->assertSame('30000.00', (string) $group['monthly_amount']);
        $this->assertSame(31, $group['eligible_days']);
        $this->assertTrue($group['unpaid_days']->isEqualTo(1));
        $this->assertTrue($group['applied_factor']->isEqualTo(1), 'the reported factor is the one actually applied to the group');
        $this->assertSame([0, 1], $group['segments']);
        $this->assertSame('5000.00', $split->amount('allowance'));
        // Segment metadata describes inputs only; no per-segment payable factor is reported.
        $this->assertSame(['from', 'to', 'eligible_days', 'unpaid_days'], array_keys($split->segments[0]));

        // The same rate across two employment episodes (rejoin with a gap), 1 unpaid day: grouped E = 26, U = 1.
        $episodes = $this->calc()->calculate($month, self::F30, [
            new SalarySegment('2026-03-01', '2026-03-10', [$this->prorated('30000.00')], 2),
            new SalarySegment('2026-03-16', '2026-03-31', [$this->prorated('30000.00')]),
        ]);
        // min(26/31, 25/30) = 25/30 → 25,000.00 (per segment it would be 9,000.00 + 15,483.87 = 24,483.87).
        $this->assertSame('25000.00', $episodes->amount('basic'));
        $this->assertSame($this->independent('30000.00', 31, self::F30, 26, '1'), $episodes->amount('basic'));

        // Calendar days is linear: grouping equals the per-segment sum.
        $calendar = $this->calc()->calculate($month, self::CAL, [
            new SalarySegment('2026-03-01', '2026-03-10', [$this->prorated('30000.00')], 2),
            new SalarySegment('2026-03-16', '2026-03-31', [$this->prorated('30000.00')]),
        ]);
        $this->assertTrue($calendar->heads['basic']->exact->isEqualTo(BigRational::of('30000')->multipliedBy('9/31')->plus(BigRational::of('30000')->multipliedBy('16/31'))));
    }

    public function test_different_rates_and_different_heads_stay_independent(): void
    {
        // 31-day month: v1 30,000 on days 1-15 with 1 unpaid day; v2 36,000 on days 16-31.
        $result = $this->calc()->calculate($this->month('2026-03'), self::F30, [
            new SalarySegment('2026-03-01', '2026-03-15', [$this->prorated('30000.00'), $this->prorated('2000.00', 'transport')], 2),
            new SalarySegment('2026-03-16', '2026-03-31', [$this->prorated('36000.00'), $this->prorated('2000.00', 'transport')]),
        ]);
        // 30,000 × min(15/31, 14/30) + 36,000 × min(16/31, 16/30) = 14,000 + 18,580.645… = 32,580.65
        $this->assertSame('32580.65', $result->amount('basic'));
        $this->assertCount(2, $result->heads['basic']->groups);
        $this->assertTrue($result->heads['basic']->groups[0]['applied_factor']->isEqualTo('14/30'));
        $this->assertTrue($result->heads['basic']->groups[1]['applied_factor']->isEqualTo('16/31'));
        // transport has one rate across both versions: one group, E = 31, U = 1 → factor 1.
        $this->assertSame('2000.00', $result->amount('transport'));
        $this->assertCount(1, $result->heads['transport']->groups);
    }

    public function test_round_once_per_head_and_exact_half_days(): void
    {
        // Two one-day groups of different rates (10.00 and 10.01) in a 31-day month, calendar days:
        // each rounded separately would be 0.32 + 0.32 = 0.64; summed exactly then rounded once: 0.65.
        $result = $this->calc()->calculate($this->month('2026-03'), self::CAL, [
            new SalarySegment('2026-03-01', '2026-03-01', [$this->prorated('10.00')]),
            new SalarySegment('2026-03-03', '2026-03-03', [$this->prorated('10.01')]),
        ]);
        $this->assertTrue($result->heads['basic']->exact->isEqualTo('2001/3100'));
        $this->assertSame('0.65', $result->amount('basic'));

        $half = $this->calc()->calculate($this->month('2026-03'), self::CAL, [$this->full('2026-03', [$this->prorated('31.00')], 3)]);
        $this->assertTrue($half->heads['basic']->exact->isEqualTo('59/2'));
        $this->assertTrue($half->segments[0]['unpaid_days']->isEqualTo('3/2'));
        $this->assertSame('29.50', $half->amount('basic'));
    }

    public function test_fixed_monthly_earnings_and_deductions_ignore_unpaid_days_but_respect_eligibility(): void
    {
        foreach ([self::CAL, self::F30] as $basis) {
            $result = $this->calc()->calculate($this->month('2026-03'), $basis, [$this->full('2026-03', [$this->prorated('30000.00'), $this->fixed('5000.00'), $this->deduction('1000.00')], 62)]);
            $this->assertSame('0.00', $result->amount('basic'));
            $this->assertSame('5000.00', $result->amount('allowance'));
            $this->assertSame('1000.00', $result->amount('deduction'), 'deductions are not floored or reduced; negative net is PAY-M3');
        }
    }

    public function test_no_eligible_employment_days_produces_no_amounts(): void
    {
        $result = $this->calc()->calculate($this->month('2026-03'), self::F30, []);
        $this->assertSame([], $result->heads);
        $this->assertSame([], $result->segments);
        $this->assertSame(31, $result->monthDays);
    }

    public function test_whole_taka_net_rounding_is_a_separate_half_up_adjustment(): void
    {
        $this->assertSame('0.50', (string) $this->calc()->wholeTakaAdjustment('15268.50'));
        $this->assertSame('-0.49', (string) $this->calc()->wholeTakaAdjustment('15268.49'));
        $this->assertSame('0.00', (string) $this->calc()->wholeTakaAdjustment('15268.00'));
        $this->assertSame('0.18', (string) $this->calc()->wholeTakaAdjustment('15268.82'));
        $this->assertRejected(PayableDayCalculationException::INVALID_AMOUNT, fn () => $this->calc()->wholeTakaAdjustment('1.005'));
    }

    public function test_non_calendar_month_periods_are_rejected(): void
    {
        $this->assertRejected(PayableDayCalculationException::NOT_CALENDAR_MONTH, fn () => PayrollMonth::fromPeriod('2026-10-01', '2026-10-14'));
        $this->assertRejected(PayableDayCalculationException::NOT_CALENDAR_MONTH, fn () => PayrollMonth::fromPeriod('2026-10-02', '2026-11-01'));
        $this->assertRejected(PayableDayCalculationException::NOT_CALENDAR_MONTH, fn () => PayrollMonth::fromPeriod('2026-02-01', '2026-03-31'));
        $this->assertRejected(PayableDayCalculationException::INVALID_DATE, fn () => PayrollMonth::fromPeriod('2026-02-01', '2026-02-30'));
    }

    public function test_invalid_inputs_and_overlapping_segments_are_rejected(): void
    {
        $month = $this->month('2026-03');
        $head = [$this->prorated('100.00')];
        $this->assertRejected(PayableDayCalculationException::INVALID_AMOUNT, fn () => $this->prorated('-1.00'));
        $this->assertRejected(PayableDayCalculationException::INVALID_AMOUNT, fn () => $this->prorated('1.005'));
        $this->assertRejected(PayableDayCalculationException::INVALID_AMOUNT, fn () => $this->prorated(' 1.00'));
        $this->assertRejected(PayableDayCalculationException::DEDUCTION_NOT_FIXED, fn () => new SegmentHead('d', HeadKind::Deduction, HeadCalculation::ProratedByPayableDays, '1.00'));
        $this->assertRejected(PayableDayCalculationException::SEGMENT_RANGE, fn () => new SalarySegment('2026-03-10', '2026-03-09', $head));
        $this->assertRejected(PayableDayCalculationException::NEGATIVE_UNITS, fn () => new SalarySegment('2026-03-01', '2026-03-31', $head, -1));
        $this->assertRejected(PayableDayCalculationException::UNPAID_EXCEEDS_ELIGIBLE, fn () => new SalarySegment('2026-03-01', '2026-03-02', $head, 5));
        $this->assertRejected(PayableDayCalculationException::EMPTY_SEGMENT_HEADS, fn () => new SalarySegment('2026-03-01', '2026-03-02', []));
        $this->assertRejected(PayableDayCalculationException::DUPLICATE_HEAD, fn () => new SalarySegment('2026-03-01', '2026-03-02', [$this->prorated('1.00'), $this->prorated('2.00')]));
        foreach ([self::CAL, self::F30] as $basis) {
            $this->assertRejected(PayableDayCalculationException::OVERLAPPING_SEGMENTS, fn () => $this->calc()->calculate($month, $basis, [
                new SalarySegment('2026-03-10', '2026-03-31', $head),
                new SalarySegment('2026-03-01', '2026-03-10', $head),
            ]));
            $this->assertRejected(PayableDayCalculationException::OVERLAPPING_SEGMENTS, fn () => $this->calc()->calculate($month, $basis, [
                new SalarySegment('2026-03-01', '2026-03-31', $head),
                new SalarySegment('2026-03-01', '2026-03-31', $head),
            ]));
            $this->assertRejected(PayableDayCalculationException::SEGMENT_OUTSIDE_MONTH, fn () => $this->calc()->calculate($month, $basis, [new SalarySegment('2026-02-28', '2026-03-05', $head)]));
            $this->assertRejected(PayableDayCalculationException::INCONSISTENT_HEAD, fn () => $this->calc()->calculate($month, $basis, [
                new SalarySegment('2026-03-01', '2026-03-10', [$this->prorated('1.00', 'x')]),
                new SalarySegment('2026-03-11', '2026-03-31', [$this->fixed('1.00', 'x')]),
            ]));
        }
    }

    public function test_unresolved_missing_and_unconfirmed_inputs_are_rejected_not_treated_as_unpaid(): void
    {
        $month = $this->month('2026-03');
        $head = [$this->prorated('100.00')];
        foreach ([
            PayableDayCalculationException::UNRESOLVED_ATTENDANCE => new SalarySegment('2026-03-01', '2026-03-31', $head, 0, 1),
            PayableDayCalculationException::MISSING_ATTENDANCE => new SalarySegment('2026-03-01', '2026-03-31', $head, 0, 0, 1),
            PayableDayCalculationException::UNCONFIRMED_LEAVE => new SalarySegment('2026-03-01', '2026-03-31', $head, 0, 0, 0, 1),
        ] as $reason => $segment) {
            foreach ([self::CAL, self::F30] as $basis) {
                $this->assertRejected($reason, fn () => $this->calc()->calculate($month, $basis, [$segment]));
            }
        }
    }

    public function test_exception_messages_never_contain_amounts(): void
    {
        try {
            new SegmentHead('basic', HeadKind::Earning, HeadCalculation::FixedMonthly, '987654.321');
            $this->fail('An invalid amount was accepted.');
        } catch (PayableDayCalculationException $e) {
            $this->assertStringNotContainsString('987654', $e->getMessage());
        }
    }

    private function assertRejected(string $reason, callable $work): void
    {
        try {
            $work();
        } catch (PayableDayCalculationException $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail('Expected rejection: '.$reason);
    }
}
