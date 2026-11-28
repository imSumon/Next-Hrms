<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceLeaveImpact extends Model
{
    use HasCanonicalUlid;

    public const PENDING = 'pending';

    public const RESOLVED = 'resolved';

    public const CORRECTION_KEPT = 'correction_kept';

    public const SUPERSEDED = 'superseded';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'employee_id',
        'work_date',
        'leave_request_id',
        'source',
        'leave_cancellation_request_id',
        'state',
        'flagged_version_id',
        'resolution_kind',
        'resolved_version_id',
        'resolved_by_user_id',
        'resolved_at',
        'resolution_reason',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }
}
