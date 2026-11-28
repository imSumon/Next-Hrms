<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One effective-dated employment fact over [effective_from, effective_to).
 * Append-only: the database refuses every change except closing an open
 * interval once, and refuses deletes. Writes go through
 * App\Employees\EmploymentAssignmentRegistry.
 */
class EmploymentAssignment extends Model
{
    use HasCanonicalUlid;

    public const UPDATED_AT = null;

    /** fact_kind => the typed reference column it fills. */
    public const KIND_COLUMNS = [
        'department' => 'department_id',
        'designation' => 'designation_id',
        'branch' => 'branch_id',
        'location' => 'location_node_id',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'employee_id',
        'employment_episode_id',
        'fact_kind',
        'department_id',
        'designation_id',
        'branch_id',
        'location_node_id',
        'effective_from',
        'source',
        'reason',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(EmploymentEpisode::class, 'employment_episode_id');
    }

    public function referenceId(): ?string
    {
        $column = self::KIND_COLUMNS[$this->fact_kind] ?? null;

        return $column === null ? null : $this->getAttribute($column);
    }
}
