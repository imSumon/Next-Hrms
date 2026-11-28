<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Optional location depth under one Branch / Site (for example a factory
 * unit), stored in the approved `location_nodes` table. The branch is fixed
 * at creation and never changes. One level only; no parent node yet.
 */
class LocationNode extends Model
{
    use HasCanonicalUlid;

    protected $table = 'location_nodes';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'status',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
