<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RosterMonth extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'roster_month',
        'lock_state',
        'locked_by_user_id',
        'locked_at',
        'reopened_by_user_id',
        'reopened_at',
        'reopen_reason',
    ];

    protected function casts(): array
    {
        return [
            'roster_month' => 'date',
            'locked_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
