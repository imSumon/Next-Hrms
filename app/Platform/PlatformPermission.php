<?php

namespace App\Platform;

/**
 * M3-A (PLATFORM-AUTH-01): the fixed platform permission registry.
 *
 * Platform permissions govern the platform only (platform security, platform
 * administrators, company lifecycle, platform audit, platform configuration).
 * None of them grants company data, company operations, approvals or a
 * maker-checker bypass (D2, AUTH-SAFE-01): company work still requires an
 * explicit, audited company membership and company grants.
 *
 * Super Admins hold every key. Platform Admins and Platform HR Admins hold only
 * keys a Super Admin delegated, and only keys their tier may hold. The same
 * lists are enforced by the database (CHECK and trigger on platform_permission_grants).
 */
final class PlatformPermission
{
    public const TIER_SUPER_ADMIN = 'super_admin';

    public const TIER_PLATFORM_ADMIN = 'platform_admin';

    public const TIER_PLATFORM_HR_ADMIN = 'platform_hr_admin';

    public const TIERS = [self::TIER_SUPER_ADMIN, self::TIER_PLATFORM_ADMIN, self::TIER_PLATFORM_HR_ADMIN];

    public const SECURITY_MANAGE = 'platform.security.manage';

    public const ADMINS_MANAGE = 'platform.admins.manage';

    public const COMPANIES_VIEW = 'platform.companies.view';

    public const COMPANIES_ONBOARD = 'platform.companies.onboard';

    public const COMPANIES_ACTIVATE = 'platform.companies.activate';

    public const COMPANIES_SUSPEND = 'platform.companies.suspend';

    public const AUDIT_READ = 'platform.audit.read';

    public const CONFIG_MANAGE = 'platform.config.manage';

    /** Every platform permission (the complete Super Admin set). */
    public const ALL = [
        self::SECURITY_MANAGE,
        self::ADMINS_MANAGE,
        self::COMPANIES_VIEW,
        self::COMPANIES_ONBOARD,
        self::COMPANIES_ACTIVATE,
        self::COMPANIES_SUSPEND,
        self::AUDIT_READ,
        self::CONFIG_MANAGE,
    ];

    /** Never delegated: platform security, administrator management, company suspension. */
    public const SUPER_ADMIN_ONLY = [self::SECURITY_MANAGE, self::ADMINS_MANAGE, self::COMPANIES_SUSPEND];

    /**
     * Keys each delegated tier may receive. D1: Platform HR Admin starts with company
     * viewing and authorized audit access; HR implementation and attendance integration
     * monitoring keys may be added here in a later approved gate (with the DB trigger).
     */
    public const DELEGABLE = [
        self::TIER_PLATFORM_ADMIN => [
            self::COMPANIES_VIEW,
            self::COMPANIES_ONBOARD,
            self::COMPANIES_ACTIVATE,
            self::AUDIT_READ,
            self::CONFIG_MANAGE,
        ],
        self::TIER_PLATFORM_HR_ADMIN => [
            self::COMPANIES_VIEW,
            self::AUDIT_READ,
        ],
    ];

    public static function exists(string $key): bool
    {
        return in_array($key, self::ALL, true);
    }

    public static function delegableTo(string $tier, string $key): bool
    {
        return in_array($key, self::DELEGABLE[$tier] ?? [], true);
    }
}
