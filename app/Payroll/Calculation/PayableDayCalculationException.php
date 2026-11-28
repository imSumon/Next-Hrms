<?php

namespace App\Payroll\Calculation;

use InvalidArgumentException;

/**
 * A calculation input was invalid or unresolved. The reason is a fixed code;
 * the message never contains salary amounts.
 */
class PayableDayCalculationException extends InvalidArgumentException
{
    public const NOT_CALENDAR_MONTH = 'not_calendar_month';

    public const INVALID_DATE = 'invalid_date';

    public const SEGMENT_OUTSIDE_MONTH = 'segment_outside_month';

    public const SEGMENT_RANGE = 'segment_range';

    public const OVERLAPPING_SEGMENTS = 'overlapping_segments';

    public const NEGATIVE_UNITS = 'negative_units';

    public const UNPAID_EXCEEDS_ELIGIBLE = 'unpaid_exceeds_eligible';

    public const UNRESOLVED_ATTENDANCE = 'unresolved_attendance';

    public const MISSING_ATTENDANCE = 'missing_attendance';

    public const UNCONFIRMED_LEAVE = 'unconfirmed_leave';

    public const INVALID_AMOUNT = 'invalid_amount';

    public const DUPLICATE_HEAD = 'duplicate_head';

    public const INCONSISTENT_HEAD = 'inconsistent_head';

    public const DEDUCTION_NOT_FIXED = 'deduction_not_fixed';

    public const EMPTY_SEGMENT_HEADS = 'empty_segment_heads';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
