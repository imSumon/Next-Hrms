<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * GAP-P1-WO-01: an employee's weekly-off weekdays for an effective date range.
 * weekdays is a bitmask of Carbon::dayOfWeek (bit 0 = Sunday); 0 is an explicit
 * "no weekly off". It replaces the company weekly-off rules for that employee
 * and range; calendar holidays and working-day exceptions still apply.
 */
class EmployeeWeeklyOffAssignment extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'employee_id',
        'weekdays',
        'effective_from',
        'effective_to',
        'reason',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'weekdays' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function isOff(int $dayOfWeek): bool
    {
        return ($this->weekdays & (1 << $dayOfWeek)) !== 0;
    }

    /**
     * @return list<int>
     */
    public function weekdayList(): array
    {
        return array_values(array_filter(range(0, 6), fn (int $day): bool => $this->isOff($day)));
    }
}
