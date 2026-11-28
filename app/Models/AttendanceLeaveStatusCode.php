<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceLeaveStatusCode extends Model
{
    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = [
        'company_id',
        'leave_type_id',
        'full_day_status_code',
        'half_day_status_code',
        'updated_by_user_id',
    ];
}
