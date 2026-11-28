<?php

namespace App\Payroll\Calculation;

use DateTimeImmutable;

/**
 * A payroll calculation period. It must be exactly one calendar month (U4);
 * D is the actual number of calendar days in it.
 */
final class PayrollMonth
{
    private function __construct(
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly int $days,
    ) {}

    /**
     * @param  string  $periodStart  Y-m-d, inclusive
     * @param  string  $periodEnd  Y-m-d, inclusive
     */
    public static function fromPeriod(string $periodStart, string $periodEnd): self
    {
        $start = self::date($periodStart);
        $end = self::date($periodEnd);
        $lastDay = $start->modify('last day of this month');
        if ($start->format('d') !== '01' || $end->format('Y-m-d') !== $lastDay->format('Y-m-d')) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::NOT_CALENDAR_MONTH,
                'Payroll can only be calculated for a complete calendar month.',
            );
        }

        return new self($start, $end, (int) $start->format('t'));
    }

    public function contains(DateTimeImmutable $date): bool
    {
        return $date >= $this->start && $date <= $this->end;
    }

    public static function date(string $value): DateTimeImmutable
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value)
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::INVALID_DATE,
                'A calculation date is not a valid Y-m-d date.',
            );
        }

        return $date;
    }
}
