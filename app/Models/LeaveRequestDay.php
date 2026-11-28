<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveRequestDay extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'company_id',
        'leave_request_id',
        'employee_id',
        'leave_date',
        'slot',
        'day_kind',
        'chargeable',
        'amount',
        'active',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'leave_date' => 'date',
            'chargeable' => 'boolean',
            'active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
