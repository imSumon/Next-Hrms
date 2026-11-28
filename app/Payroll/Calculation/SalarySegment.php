<?php

namespace App\Payroll\Calculation;

use DateTimeImmutable;

/**
 * A contiguous run of employment-eligible calendar days inside one payroll
 * month, covered by one employment episode and one salary version.
 *
 * E is the number of days from `from` to `to` inclusive. Attendance arrives
 * already resolved: `unpaidHalfUnits` counts unpaid half days (2 per full
 * day), so half-day leave is exact. Anything still unresolved is carried as a
 * count and makes the calculation refuse; it is never treated as unpaid.
 */
final class SalarySegment
{
    public readonly DateTimeImmutable $from;

    public readonly DateTimeImmutable $to;

    public readonly int $eligibleDays;

    /**
     * @param  list<SegmentHead>  $heads
     * @param  int  $unpaidHalfUnits  resolved unpaid absence and unpaid leave, in half days
     * @param  int  $unresolvedAttendanceDays  incomplete or other-status days without an HR decision (U6)
     * @param  int  $missingAttendanceDays  eligible days with no finalized handoff line (P3)
     * @param  int  $unconfirmedLeaveHalfUnits  leave half days whose leave type has no confirmed payment treatment (P8)
     */
    public function __construct(
        string $from,
        string $to,
        public readonly array $heads,
        public readonly int $unpaidHalfUnits = 0,
        public readonly int $unresolvedAttendanceDays = 0,
        public readonly int $missingAttendanceDays = 0,
        public readonly int $unconfirmedLeaveHalfUnits = 0,
    ) {
        $this->from = PayrollMonth::date($from);
        $this->to = PayrollMonth::date($to);
        if ($this->to < $this->from) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::SEGMENT_RANGE,
                'A salary segment ends before it starts.',
            );
        }
        foreach ([$unpaidHalfUnits, $unresolvedAttendanceDays, $missingAttendanceDays, $unconfirmedLeaveHalfUnits] as $count) {
            if ($count < 0) {
                throw new PayableDayCalculationException(
                    PayableDayCalculationException::NEGATIVE_UNITS,
                    'Attendance counts cannot be negative.',
                );
            }
        }
        $this->eligibleDays = (int) $this->from->diff($this->to)->days + 1;
        if ($unpaidHalfUnits > 2 * $this->eligibleDays) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::UNPAID_EXCEEDS_ELIGIBLE,
                'Unpaid days cannot exceed the eligible days of a segment.',
            );
        }
        if ($heads === []) {
            throw new PayableDayCalculationException(
                PayableDayCalculationException::EMPTY_SEGMENT_HEADS,
                'A salary segment needs the heads of its salary version.',
            );
        }
        $seen = [];
        foreach ($heads as $head) {
            if (isset($seen[$head->headId])) {
                throw new PayableDayCalculationException(
                    PayableDayCalculationException::DUPLICATE_HEAD,
                    'A salary head appears twice in one segment.',
                );
            }
            $seen[$head->headId] = true;
        }
    }
}
