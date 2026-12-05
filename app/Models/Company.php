<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasCanonicalUlid;

    public const STATUS_ACTIVE = 'Active';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /** M3-A (D4): not authorized for any company session; all data is kept. */
    public const STATUS_SUSPENDED = 'Suspended';

    public $incrementing = false;

    protected $keyType = 'string';

    /** M3-C (D1): newly onboarded; no company operation until an authorized activation. */
    public const STATUS_PENDING = 'Pending';

    protected $fillable = [
        'company_name',
        'status',
    ];

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }
}
