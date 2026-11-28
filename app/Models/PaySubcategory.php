<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PAY-M1b-1: a company-defined salary-head subcategory (Level 2), a display
 * grouping under a system-defined main category (kind: earning or deduction).
 * The database freezes code and kind, makes deactivation one-way, and refuses
 * deletes. A subcategory's name never decides whether a head can be paid; that
 * is the head's purpose (decision document section 18).
 */
class PaySubcategory extends Model
{
    use HasCanonicalUlid;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'pay_component_subcategories';

    protected $keyType = 'string';

    /**
     * Activation and deactivation fields are deliberately not mass assignable.
     */
    protected $fillable = [
        'company_id',
        'kind',
        'code',
        'name',
        'display_order',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'display_order' => 'integer',
            'active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Company and kind consistency is enforced by the composite foreign key (company_id, subcategory_id, kind).
     */
    public function components(): HasMany
    {
        return $this->hasMany(PayComponent::class, 'subcategory_id');
    }
}
