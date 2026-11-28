<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ATT-CALC-UAT-09: an audited decision that one overlapping electronic punch
 * belongs to exactly one of its two candidate attendance dates. The punch event
 * itself is never changed; decided records are final (database trigger).
 */
class AttendancePunchAttribution extends Model
{
    use HasCanonicalUlid;

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'employee_id',
        'punch_event_id',
        'earlier_work_date',
        'later_work_date',
        'selected_work_date',
        'state',
        'reason',
        'evidence',
        'requested_by_user_id',
        'requested_at',
        'decided_by_user_id',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'earlier_work_date' => 'date',
            'later_work_date' => 'date',
            'selected_work_date' => 'date',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function punchEvent(): BelongsTo
    {
        return $this->belongsTo(PunchEvent::class, 'punch_event_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** ATT-CALC-UAT-19: the requesting user, read for the display name only. */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
