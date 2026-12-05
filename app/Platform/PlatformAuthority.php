<?php

namespace App\Platform;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\AuditEvent;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\PlatformPermissionGrant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * M3-A (PLATFORM-AUTH-01): the single decision point for platform permissions,
 * and the only writer of platform administrators and platform grants.
 *
 * - Only an active platform administrator holds platform permissions; a Super Admin
 *   holds every key, other tiers only delegated keys their tier may hold.
 * - Platform permissions never authorize company data or company operations: this
 *   class is not consulted by any company-level check (AUTH-SAFE-01, D2).
 * - Escalation is refused: only a Super Admin (platform.admins.manage) appoints,
 *   (de)activates and grants; nobody grants to themselves; Super-Admin-only keys are
 *   never delegated; the last active Super Admin cannot be deactivated.
 * - Every change writes one append-only platform audit event in the same transaction.
 */
final class PlatformAuthority
{
    public function administrator(User|string $user): ?PlatformAdministrator
    {
        $userId = $user instanceof User ? (string) $user->id : $user;

        return PlatformAdministrator::query()
            ->where('user_id', $userId)
            ->where('status', PlatformAdministrator::STATUS_ACTIVE)
            ->first();
    }

    public function tier(User|string $user): ?string
    {
        return $this->administrator($user)?->tier;
    }

    /**
     * @return list<string>
     */
    public function permissions(User|string $user): array
    {
        $administrator = $this->administrator($user);
        if (! $administrator instanceof PlatformAdministrator) {
            return [];
        }
        if ($administrator->tier === PlatformPermission::TIER_SUPER_ADMIN) {
            return PlatformPermission::ALL;
        }
        $granted = PlatformPermissionGrant::query()
            ->where('platform_administrator_id', $administrator->id)
            ->pluck('permission_key')
            ->map(fn ($key): string => (string) $key)
            ->all();

        // Defence in depth: only keys this tier may hold count, in registry order.
        return array_values(array_filter(
            PlatformPermission::ALL,
            fn (string $key): bool => in_array($key, $granted, true) && PlatformPermission::delegableTo($administrator->tier, $key),
        ));
    }

    public function can(User|string|null $user, string $permission): bool
    {
        if ($user === null || ! PlatformPermission::exists($permission)) {
            return false;
        }

        return in_array($permission, $this->permissions($user), true);
    }

    public function appoint(User $actor, User $target, string $tier, string $reason): PlatformAdministrator
    {
        $reason = $this->reason($reason);
        if (! in_array($tier, PlatformPermission::TIERS, true)) {
            throw new RuntimeException('Unknown platform tier.');
        }

        return DB::transaction(function () use ($actor, $target, $tier, $reason): PlatformAdministrator {
            $this->requireManager($actor);
            if (PlatformAdministrator::query()->where('user_id', $target->id)->lockForUpdate()->exists()) {
                throw new RuntimeException('That user already has a platform administrator record. Nothing was changed.');
            }
            $administrator = PlatformAdministrator::query()->create([
                'user_id' => $target->id,
                'tier' => $tier,
                'status' => PlatformAdministrator::STATUS_ACTIVE,
                'appointed_by_user_id' => $actor->id,
            ]);
            $this->audit($actor, PlatformAuditEvent::ACTION_ADMINISTRATOR_APPOINTED, PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR, (string) $administrator->id, null, null,
                ['user_id' => (string) $target->id, 'tier' => $tier, 'status' => PlatformAdministrator::STATUS_ACTIVE], $reason);

            return $administrator;
        });
    }

    public function setStatus(User $actor, PlatformAdministrator $administrator, string $status, string $reason): PlatformAdministrator
    {
        $reason = $this->reason($reason);
        if (! in_array($status, [PlatformAdministrator::STATUS_ACTIVE, PlatformAdministrator::STATUS_INACTIVE], true)) {
            throw new RuntimeException('Unknown platform administrator status.');
        }

        return DB::transaction(function () use ($actor, $administrator, $status, $reason): PlatformAdministrator {
            $this->requireManager($actor);
            DB::select("SELECT pg_advisory_xact_lock(hashtext('platform_administrators.super_admin'))");
            $current = PlatformAdministrator::query()->lockForUpdate()->findOrFail($administrator->id);
            if ($current->status === $status) {
                return $current;
            }
            if ($current->tier === PlatformPermission::TIER_SUPER_ADMIN && $status !== PlatformAdministrator::STATUS_ACTIVE
                && ! PlatformAdministrator::query()->where('tier', PlatformPermission::TIER_SUPER_ADMIN)
                    ->where('status', PlatformAdministrator::STATUS_ACTIVE)->where('id', '!=', $current->id)->exists()) {
                throw new RuntimeException('The last active Super Admin cannot be deactivated. Nothing was changed.');
            }
            $previous = $current->status;
            $current->status = $status;
            $current->save();
            $this->audit($actor, PlatformAuditEvent::ACTION_ADMINISTRATOR_STATUS_CHANGED, PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR, (string) $current->id, null,
                ['status' => $previous], ['status' => $status, 'user_id' => (string) $current->user_id, 'tier' => $current->tier], $reason);

            return $current;
        });
    }

    public function grant(User $actor, PlatformAdministrator $administrator, string $permission, string $reason): void
    {
        $reason = $this->reason($reason);
        DB::transaction(function () use ($actor, $administrator, $permission, $reason): void {
            $this->requireManager($actor);
            $current = PlatformAdministrator::query()->lockForUpdate()->findOrFail($administrator->id);
            if ((string) $current->user_id === (string) $actor->id) {
                throw new RuntimeException('Platform permissions cannot be granted to yourself. Nothing was changed.');
            }
            if ($current->status !== PlatformAdministrator::STATUS_ACTIVE) {
                throw new RuntimeException('Platform permissions are granted only to active platform administrators. Nothing was changed.');
            }
            if (! PlatformPermission::delegableTo($current->tier, $permission)) {
                throw new RuntimeException('That permission cannot be delegated to this platform tier. Nothing was changed.');
            }
            $exists = PlatformPermissionGrant::query()->where('platform_administrator_id', $current->id)->where('permission_key', $permission)->exists();
            if ($exists) {
                return;
            }
            PlatformPermissionGrant::query()->insert([
                'platform_administrator_id' => $current->id,
                'permission_key' => $permission,
                'granted_by_user_id' => $actor->id,
                'granted_at' => now(),
            ]);
            $this->audit($actor, PlatformAuditEvent::ACTION_PERMISSION_GRANTED, PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR, (string) $current->id, null,
                null, ['permission' => $permission, 'user_id' => (string) $current->user_id, 'tier' => $current->tier], $reason);
        });
    }

    public function revoke(User $actor, PlatformAdministrator $administrator, string $permission, string $reason): void
    {
        $reason = $this->reason($reason);
        DB::transaction(function () use ($actor, $administrator, $permission, $reason): void {
            $this->requireManager($actor);
            $deleted = PlatformPermissionGrant::query()->where('platform_administrator_id', $administrator->id)->where('permission_key', $permission)->delete();
            if ($deleted === 0) {
                return;
            }
            $this->audit($actor, PlatformAuditEvent::ACTION_PERMISSION_REVOKED, PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR, (string) $administrator->id, null,
                ['permission' => $permission], ['user_id' => (string) $administrator->user_id], $reason);
        });
    }

    /**
     * M3-C (D1) lifecycle: Pending -> Active and Suspended -> Active need
     * platform.companies.activate; Active -> Suspended needs platform.companies.suspend
     * (Super Admin only). Pending is never suspended and nothing returns to Pending.
     * Withdrawn companies are not handled here. Company data is never changed.
     */
    public function setCompanyStatus(User $actor, Company $company, string $status, string $reason): Company
    {
        $reason = $this->reason($reason);
        $required = match ($status) {
            Company::STATUS_SUSPENDED => PlatformPermission::COMPANIES_SUSPEND,
            Company::STATUS_ACTIVE => PlatformPermission::COMPANIES_ACTIVATE,
            default => throw new RuntimeException('Only Active or Suspended can be set here.'),
        };

        return DB::transaction(function () use ($actor, $company, $status, $required, $reason): Company {
            if (! $this->can($actor, $required)) {
                throw new PlatformAuthorizationException('Platform permission '.$required.' is required.');
            }
            $current = Company::query()->lockForUpdate()->findOrFail($company->id);
            $previous = (string) $current->status;
            if ($previous === $status) {
                return $current;
            }
            $allowed = $status === Company::STATUS_ACTIVE
                ? [Company::STATUS_PENDING, Company::STATUS_SUSPENDED]
                : [Company::STATUS_ACTIVE];
            if (! in_array($previous, $allowed, true)) {
                throw new RuntimeException($status === Company::STATUS_ACTIVE
                    ? 'Only Pending or Suspended companies can be activated. Nothing was changed.'
                    : 'Only Active companies can be suspended. Nothing was changed.');
            }
            $current->status = $status;
            $current->save();
            $this->audit($actor, PlatformAuditEvent::ACTION_COMPANY_STATUS_CHANGED, PlatformAuditEvent::SUBJECT_COMPANY, (string) $current->id, (string) $current->id,
                ['status' => $previous], ['status' => $status], $reason);

            return $current;
        });
    }

    /**
     * M3-C (D1): onboard a company. It is created Pending, so no company operation is
     * possible until an authorized activation. Requires platform.companies.onboard.
     */
    public function onboardCompany(User $actor, string $name, ?string $code, string $reason): Company
    {
        $reason = $this->reason($reason);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 200) {
            throw new RuntimeException('A company name of 2 to 200 characters is required. Nothing was changed.');
        }
        $code = $code === null ? null : strtoupper(trim($code));
        if ($code === '') {
            $code = null;
        }
        if ($code !== null && preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/D', $code) !== 1) {
            throw new RuntimeException('A company code uses 2 to 30 letters, digits or hyphens. Nothing was changed.');
        }

        return DB::transaction(function () use ($actor, $name, $code, $reason): Company {
            if (! $this->can($actor, PlatformPermission::COMPANIES_ONBOARD)) {
                throw new PlatformAuthorizationException('Platform permission '.PlatformPermission::COMPANIES_ONBOARD.' is required.');
            }
            if (Company::query()->whereRaw('lower(company_name) = ?', [mb_strtolower($name)])->exists()) {
                throw new RuntimeException('A company with that name already exists. Nothing was changed.');
            }
            if ($code !== null && Company::query()->where('company_code', $code)->exists()) {
                throw new RuntimeException('That company code is already in use. Nothing was changed.');
            }
            $company = new Company;
            $company->forceFill(['company_name' => $name, 'company_code' => $code, 'status' => Company::STATUS_PENDING]);
            $company->save();
            $this->audit($actor, PlatformAuditEvent::ACTION_COMPANY_ONBOARDED, PlatformAuditEvent::SUBJECT_COMPANY, (string) $company->id, (string) $company->id,
                null, ['status' => Company::STATUS_PENDING, 'company_name' => $name, 'company_code' => $code], $reason);

            return $company;
        });
    }

    /**
     * M3-C (D2): authorize one existing user for one company (Super Admin only, through
     * platform.security.manage). Creates or reactivates exactly one membership with the
     * two explicitly chosen membership flags. Never grants attendance, leave, payroll,
     * punch or approval permissions, never links an employee, never authorizes oneself.
     */
    public function authorizeMembership(User $actor, Company $company, User $target, bool $manageEmployees, bool $manageOrganizationMasters, string $reason): CompanyMembership
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $company, $target, $manageEmployees, $manageOrganizationMasters, $reason): CompanyMembership {
            $this->requireSecurityManager($actor);
            if ((string) $actor->id === (string) $target->id) {
                throw new RuntimeException('Company access cannot be authorized for yourself. Nothing was changed.');
            }
            $current = Company::query()->lockForUpdate()->findOrFail($company->id);
            if (! in_array($current->status, [Company::STATUS_PENDING, Company::STATUS_ACTIVE, Company::STATUS_SUSPENDED], true)) {
                throw new RuntimeException('Company access is not authorized for a withdrawn company. Nothing was changed.');
            }
            $membership = CompanyMembership::query()->where('user_id', $target->id)->where('company_id', $current->id)->lockForUpdate()->first();
            $previous = $membership === null ? null : [
                'status' => (string) $membership->status,
                'can_manage_employees' => (bool) $membership->can_manage_employees,
                'can_manage_organization_masters' => (bool) $membership->can_manage_organization_masters,
            ];
            $next = ['status' => 'active', 'can_manage_employees' => $manageEmployees, 'can_manage_organization_masters' => $manageOrganizationMasters];
            if ($previous === $next) {
                return $membership;
            }
            if ($membership === null) {
                $membership = new CompanyMembership;
                $membership->forceFill(['user_id' => (string) $target->id, 'company_id' => (string) $current->id] + $next);
            } else {
                $membership->forceFill($next);
            }
            $membership->save();

            $values = $next + ['user_id' => (string) $target->id, 'company_id' => (string) $current->id];
            $this->audit($actor, PlatformAuditEvent::ACTION_MEMBERSHIP_AUTHORIZED, PlatformAuditEvent::SUBJECT_COMPANY_MEMBERSHIP, (string) $membership->id, (string) $current->id,
                $previous, $values, $reason);
            $this->companyAudit($actor, $current, $membership, AuditEvent::ACTION_MEMBERSHIP_PROVISIONED, $previous,
                $values + ['operation' => $previous === null ? 'authorize' : 'update', 'authorized_via' => PlatformPermission::SECURITY_MANAGE], $reason);

            return $membership;
        });
    }

    /** M3-C (D2): revoke one company membership (Super Admin only). Takes effect on the next request. */
    public function revokeMembership(User $actor, CompanyMembership $membership, string $reason): CompanyMembership
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $membership, $reason): CompanyMembership {
            $this->requireSecurityManager($actor);
            $current = CompanyMembership::query()->lockForUpdate()->findOrFail($membership->id);
            if ((string) $current->user_id === (string) $actor->id) {
                throw new RuntimeException('Your own company access is changed by another Super Admin. Nothing was changed.');
            }
            if ($current->status !== 'active') {
                return $current;
            }
            $company = Company::query()->findOrFail($current->company_id);
            $current->status = 'inactive';
            $current->save();
            $values = ['status' => 'inactive', 'user_id' => (string) $current->user_id, 'company_id' => (string) $current->company_id];
            $this->audit($actor, PlatformAuditEvent::ACTION_MEMBERSHIP_REVOKED, PlatformAuditEvent::SUBJECT_COMPANY_MEMBERSHIP, (string) $current->id, (string) $current->company_id,
                ['status' => 'active'], $values, $reason);
            $this->companyAudit($actor, $company, $current, AuditEvent::ACTION_MEMBERSHIP_DEACTIVATED, ['status' => 'active'],
                $values + ['operation' => 'revoke', 'authorized_via' => PlatformPermission::SECURITY_MANAGE], $reason);

            return $current;
        });
    }

    private function requireSecurityManager(User $actor): void
    {
        if (! $this->can($actor, PlatformPermission::SECURITY_MANAGE)) {
            throw new PlatformAuthorizationException('Only an active Super Admin authorizes company access.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function companyAudit(User $actor, Company $company, CompanyMembership $membership, string $action, ?array $previous, array $new, string $reason): void
    {
        AuditEvent::query()->create([
            'company_id' => (string) $company->id,
            'subject_kind' => AuditEvent::SUBJECT_COMPANY_MEMBERSHIP,
            'subject_id' => (string) $membership->id,
            'action_kind' => $action,
            'acting_user_id' => (string) $actor->id,
            'acted_at' => now(),
            'previous_value' => $previous,
            'new_value' => $new,
            'reason' => $reason,
        ]);
    }

    private function requireManager(User $actor): void
    {
        if (! $this->can($actor, PlatformPermission::ADMINS_MANAGE)) {
            throw new PlatformAuthorizationException('Only an active Super Admin manages platform administrators and their permissions.');
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new RuntimeException('A reason (at most 1000 characters) is required. Nothing was changed.');
        }

        return $reason;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(User $actor, string $action, string $subjectKind, string $subjectId, ?string $companyId, ?array $previous, array $new, string $reason): void
    {
        PlatformAuditEvent::query()->create([
            'acting_user_id' => (string) $actor->id,
            'action_kind' => $action,
            'subject_kind' => $subjectKind,
            'subject_id' => $subjectId,
            'company_id' => $companyId,
            'previous_value' => $previous,
            'new_value' => $new,
            'reason' => $reason,
            'source' => 'web',
            'acted_at' => now(),
        ]);
    }
}
