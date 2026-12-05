<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * M3-A: a platform permission delegated by a Super Admin. Composite key; inserted or
 * deleted only through App\Platform\PlatformAuthority (never updated).
 */
class PlatformPermissionGrant extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['platform_administrator_id', 'permission_key', 'granted_by_user_id', 'granted_at'];
}
