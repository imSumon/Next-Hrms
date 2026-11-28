<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveApprovalSetting extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'company_id';

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'approval_levels',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'approval_levels' => 'integer',
        ];
    }
}
