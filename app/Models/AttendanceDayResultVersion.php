<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceDayResultVersion extends Model
{
    use HasCanonicalUlid;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'employee_id',
        'work_date',
        'shift_version_id',
        'status_code',
        'incomplete',
        'late_seconds',
        'early_seconds',
        'selected_in_event_id',
        'selected_out_event_id',
        'generation_kind',
        'correction_id',
        'previous_version_id',
        'roster_source_day_id',
        'override_in_at',
        'override_out_at',
        'override_in_request_id',
        'override_out_request_id',
        'calculated_at',
        'day_kind',
        'overridden_calendar_day_kind',
        'ignored_duplicate_event_ids',
        'leave_request_id',
        'leave_portion',
        'second_half_leave_request_id',
        'approved_non_working_outcome',
        // ATT-CALC-LOGIC-03: the unresolved lone punch, and how a lone punch's side was decided.
        'unclassified_event_id',
        'single_punch_basis',
    ];

    /** @var list<string> ATT-CALC-LOGIC-03: allowed single_punch_basis values (also enforced by the database). */
    public const SINGLE_PUNCH_BASES = ['position_in', 'position_out', 'unclassified', 'out_by_approved_in', 'in_by_approved_out'];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'incomplete' => 'boolean',
            'late_seconds' => 'integer',
            'early_seconds' => 'integer',
            'override_in_at' => 'datetime',
            'override_out_at' => 'datetime',
            'calculated_at' => 'datetime',
            'ignored_duplicate_event_ids' => 'array',
        ];
    }

    public function selectedIn(): BelongsTo
    {
        return $this->belongsTo(PunchEvent::class, 'selected_in_event_id');
    }

    public function selectedOut(): BelongsTo
    {
        return $this->belongsTo(PunchEvent::class, 'selected_out_event_id');
    }

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_version_id');
    }

    /**
     * Whether the employee worked this non-working day. An approved correction's
     * recorded outcome decides; without one (a historical correction, an
     * unspecified status, or no correction) a selected in-punch or an approved
     * missing in-punch does.
     */
    public function workedOnNonWorkingDay(): bool
    {
        $outcome = $this->generation_kind === 'correction' ? $this->getAttribute('approved_non_working_outcome') : null;

        return match ($outcome) {
            'worked' => true,
            'not_worked' => false,
            default => $this->selected_in_event_id !== null || $this->override_in_request_id !== null,
        };
    }
}
