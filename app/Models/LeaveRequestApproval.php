<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;

class LeaveRequestApproval extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'leave_request_id',
        'approval_level',
        'decision',
        'note',
        'acted_by_user_id',
        'acted_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'approval_level' => 'integer',
            'acted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
