<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M3-A: one platform tier per user. Never deleted; the tier is fixed (database trigger).
 * Written only through App\Platform\PlatformAuthority or the guarded bootstrap command.
 */
class PlatformAdministrator extends Model
{
    use HasCanonicalUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['user_id', 'tier', 'status', 'appointed_by_user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grants(): HasMany
    {
        return $this->hasMany(PlatformPermissionGrant::class);
    }
}
