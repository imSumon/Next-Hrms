<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PAY-M1a: one salary version for an employee over the half-open interval
 * [effective_from, effective_to) (DQ-1), within one employment episode (DQ-3).
 *
 * Append-only history. The database permits only closing an open version once,
 * or voiding the latest non-voided version (DQ-2 as amended). Nothing reopens,
 * un-voids or reactivates a version; restoring a salary is an explicit new
 * version. line_count is declared at creation, never changes, and must equal
 * the number of lines at commit (Option D). This model offers no method that
 * closes, voids or reactivates; those belong to a future, separately approved
 * service.
 */
class EmployeeSalaryAssignment extends Model
{
    use HasCanonicalUlid;

    public const CURRENCY_BDT = 'BDT';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_UAT_FIXTURE = 'uat_fixture';

    public const SOURCE_MIGRATION = 'migration';

    /** The deferred constraint a service forces early with SET CONSTRAINTS ... IMMEDIATE. */
    public const DEFERRED_LINE_CHECK = 'employee_salary_assignments_has_earning';

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'employee_salary_assignments';

    protected $keyType = 'string';

    /**
     * Closing and voiding fields are deliberately not mass assignable.
     */
    protected $fillable = [
        'company_id',
        'employee_id',
        'employment_episode_id',
        'version',
        'previous_assignment_id',
        'effective_from',
        'currency',
        'source',
        'reason',
        'line_count',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'line_count' => 'integer',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
            'created_at' => 'datetime',
            'closed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * The last day this version applies, inclusive (effective_to is exclusive); null when open.
     */
    public function effectiveUntilInclusive(): ?CarbonImmutable
    {
        $end = $this->effective_to;

        return $end instanceof CarbonImmutable ? $end->subDay() : null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Company consistency is enforced by the composite foreign key (company_id, employee_id).
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employmentEpisode(): BelongsTo
    {
        return $this->belongsTo(EmploymentEpisode::class);
    }

    public function previousAssignment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_assignment_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(EmployeeSalaryAssignmentLine::class, 'salary_assignment_id');
    }
}
