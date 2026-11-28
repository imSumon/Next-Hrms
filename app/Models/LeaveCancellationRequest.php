<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveCancellationRequest extends Model
{
    use HasCanonicalUlid;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'leave_request_id',
        'employee_id',
        'state',
        'request_channel',
        'reason',
        'requested_by_user_id',
        'requested_at',
        'closed_by_user_id',
        'closed_at',
        'close_note',
        'attendance_impact',
        'attendance_impact_state',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'closed_at' => 'datetime',
            'attendance_impact' => 'array',
        ];
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }
}
