<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveApprover extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'company_id',
        'user_id',
        'approval_level',
        'authorized_at',
    ];

    protected function casts(): array
    {
        return [
            'approval_level' => 'integer',
            'authorized_at' => 'datetime',
        ];
    }
}
