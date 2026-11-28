<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceCalendarDay extends Model
{
    use HasCanonicalUlid;

    public const HOLIDAY = 'holiday';

    public const WORKING_DAY = 'working_day';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'calendar_date',
        'day_kind',
        'name',
    ];

    protected function casts(): array
    {
        return [
            'calendar_date' => 'date',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
