<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PAY-M2A-S2: one version of a company's payroll policy (decision document
 * sections 28.4 and 28.8). Lifecycle draft -> published -> withdrawn is
 * enforced by PayrollPolicyRegistry and again by the database guard trigger.
 * Nothing is mass assignable except the creation fields; lifecycle fields are
 * set only by the registry.
 */
class PayrollPolicyVersion extends Model
{
    use HasCanonicalUlid;

    public const STATE_DRAFT = 'draft';

    public const STATE_PUBLISHED = 'published';

    public const STATE_WITHDRAWN = 'withdrawn';

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'payroll_policy_versions';

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'version_number',
        'effective_from',
        'calculation_basis',
        'round_net_to_whole_taka',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'revision' => 'integer',
            'effective_from' => 'date',
            'round_net_to_whole_taka' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
