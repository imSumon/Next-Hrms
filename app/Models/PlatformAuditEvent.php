<?php

namespace App\Models;

use App\Models\Concerns\HasCanonicalUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * M3-A: append-only platform audit (UPDATE, DELETE and TRUNCATE refused by the database).
 */
class PlatformAuditEvent extends Model
{
    use HasCanonicalUlid;

    public const SUBJECT_PLATFORM_ADMINISTRATOR = 'platform_administrator';

    public const SUBJECT_COMPANY = 'company';

    /** M3-C: a company membership authorized or revoked by a Super Admin. */
    public const SUBJECT_COMPANY_MEMBERSHIP = 'company_membership';

    public const ACTION_SUPER_ADMIN_BOOTSTRAPPED = 'platform_super_admin_bootstrapped';

    public const ACTION_ADMINISTRATOR_APPOINTED = 'platform_administrator_appointed';

    public const ACTION_ADMINISTRATOR_STATUS_CHANGED = 'platform_administrator_status_changed';

    public const ACTION_PERMISSION_GRANTED = 'platform_permission_granted';

    public const ACTION_PERMISSION_REVOKED = 'platform_permission_revoked';

    public const ACTION_COMPANY_STATUS_CHANGED = 'platform_company_status_changed';

    /** M3-C: company onboarding (created Pending) and company access authorization. */
    public const ACTION_COMPANY_ONBOARDED = 'platform_company_onboarded';

    public const ACTION_MEMBERSHIP_AUTHORIZED = 'platform_membership_authorized';

    public const ACTION_MEMBERSHIP_REVOKED = 'platform_membership_revoked';

    /** Every platform action kind, for the audit viewer filter. */
    public const ACTIONS = [
        self::ACTION_SUPER_ADMIN_BOOTSTRAPPED,
        self::ACTION_ADMINISTRATOR_APPOINTED,
        self::ACTION_ADMINISTRATOR_STATUS_CHANGED,
        self::ACTION_PERMISSION_GRANTED,
        self::ACTION_PERMISSION_REVOKED,
        self::ACTION_COMPANY_STATUS_CHANGED,
        self::ACTION_COMPANY_ONBOARDED,
        self::ACTION_MEMBERSHIP_AUTHORIZED,
        self::ACTION_MEMBERSHIP_REVOKED,
        self::ACTION_UAT_QUICK_LOGIN,
    ];

    public const SUBJECTS = [self::SUBJECT_PLATFORM_ADMINISTRATOR, self::SUBJECT_COMPANY, self::SUBJECT_COMPANY_MEMBERSHIP];

    /** M3-B: guarded local UAT quick login of a synthetic platform account (no company). */
    public const ACTION_UAT_QUICK_LOGIN = 'platform_uat_quick_login';

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'acting_user_id', 'action_kind', 'subject_kind', 'subject_id', 'company_id',
        'previous_value', 'new_value', 'reason', 'source', 'acted_at',
    ];

    protected function casts(): array
    {
        return ['previous_value' => 'array', 'new_value' => 'array', 'acted_at' => 'datetime'];
    }
}
