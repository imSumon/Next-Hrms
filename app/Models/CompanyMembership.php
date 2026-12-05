<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMembership extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'user_id',
        'company_id',
        'status',
        'can_manage_employees',
        'can_manage_organization_masters',
        'employee_id',
    ];

    protected function casts(): array
    {
        return [
            'can_manage_employees' => 'boolean',
            'can_manage_organization_masters' => 'boolean',
        ];
    }

    /**
     * M2 (D-LOCAL-03): the memberships a user may select or keep as the active company:
     * an active membership in an active company. Ordered by company name for display.
     */
    public static function authorizedFor(string $userId): Builder
    {
        return static::query()
            ->where('company_memberships.user_id', $userId)
            ->where('company_memberships.status', 'active')
            ->whereHas('company', fn (Builder $company) => $company->where('status', 'Active'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
