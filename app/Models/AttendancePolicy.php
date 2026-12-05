<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePolicy extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'timezone',
        'shift_winner',
        'punch_selection',
        'grace_seconds',
        'late_measured_from',
        'early_threshold_seconds',
        'present_status_code',
        'incomplete_status_code',
        'correction_fields',
        'working_day_code',
        'non_working_day_code',
        'non_working_status_code',
        'non_working_attended_status_code',
        'missing_punch_requests',
        'employee_future_roster_visible',
        'holiday_status_code',
        'holiday_attended_status_code',
        'combined_leave_status_code',
        // ATT-CALC-LOGIC-03: 'treat_as_in' (default) or 'by_shift_position'.
        'single_punch_rule',
        'duplicate_punch_seconds',
    ];

    /** ATT-CALC-LOGIC-03: the existing behaviour; a lone punch is the arrival. */
    public const SINGLE_PUNCH_TREAT_AS_IN = 'treat_as_in';

    /** ATT-CALC-LOGIC-03: classify a lone punch by its position in the scheduled shift (D3). */
    public const SINGLE_PUNCH_BY_SHIFT_POSITION = 'by_shift_position';

    /** @var list<string> */
    public const SINGLE_PUNCH_RULES = [self::SINGLE_PUNCH_TREAT_AS_IN, self::SINGLE_PUNCH_BY_SHIFT_POSITION];

    /**
     * ATT-FIX-02: the correction fields a company may allow, matching the
     * attendance_policies_correction_fields_chk constraint: none, or the status code.
     *
     * @var list<string>
     */
    public const CORRECTION_FIELD_OPTIONS = ['', 'status_code'];

    protected function casts(): array
    {
        return [
            'duplicate_punch_seconds' => 'integer',
            'grace_seconds' => 'integer',
            'early_threshold_seconds' => 'integer',
            'missing_punch_requests' => 'boolean',
            'employee_future_roster_visible' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function allowsStatusCorrection(): bool
    {
        return $this->correction_fields === 'status_code';
    }

    public function isNonWorkingStatus(?string $statusCode): bool
    {
        return $statusCode !== null
            && in_array($statusCode, array_filter([
                $this->non_working_status_code,
                $this->non_working_attended_status_code,
                $this->holiday_status_code,
                $this->holiday_attended_status_code,
            ]), true);
    }

    /**
     * Status for a non-working day. Holidays use the holiday codes and fall back
     * to the non-working codes when those are not configured.
     */
    public function nonWorkingStatus(string $dayKind, bool $attended): ?string
    {
        if ($dayKind === 'holiday') {
            $status = $attended ? ($this->holiday_attended_status_code ?? $this->holiday_status_code) : $this->holiday_status_code;
            if ($status !== null) {
                return $status;
            }
        }

        return $attended && $this->non_working_attended_status_code !== null ? $this->non_working_attended_status_code : $this->non_working_status_code;
    }

    /**
     * What an approved status means on a non-working day under these codes:
     * worked, not_worked, or unspecified when the status is neither code or the
     * codes do not tell attendance apart. Null for any other day kind.
     */
    public function nonWorkingOutcome(?string $dayKind, ?string $statusCode): ?string
    {
        if (! in_array($dayKind, ['weekly_off', 'holiday', 'roster_off'], true)) {
            return null;
        }
        $worked = $this->nonWorkingStatus($dayKind, true);
        $notWorked = $this->nonWorkingStatus($dayKind, false);
        if ($statusCode === null || $worked === $notWorked) {
            return 'unspecified';
        }

        return match ($statusCode) {
            $worked => 'worked',
            $notWorked => 'not_worked',
            default => 'unspecified',
        };
    }
}
