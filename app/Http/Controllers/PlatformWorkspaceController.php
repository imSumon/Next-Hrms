<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Platform\PlatformAuthority;
use App\Platform\PlatformPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * M3-B: read-only platform workspace API for active platform administrators.
 *
 * - Never binds or implies a company context and is never used for company operations
 *   (D-PLAT-02): company HR data still needs an explicit company membership.
 * - Every section is computed from the database and returned only when the caller's
 *   current platform permissions allow it (checked on each request).
 * - Company figures are aggregate counts only; no employee or user records are returned.
 */
class PlatformWorkspaceController extends Controller
{
    private const TIER_LABELS = [
        PlatformPermission::TIER_SUPER_ADMIN => 'Super Admin',
        PlatformPermission::TIER_PLATFORM_ADMIN => 'Platform Admin',
        PlatformPermission::TIER_PLATFORM_HR_ADMIN => 'Platform HR Admin',
    ];

    public function __construct(private PlatformAuthority $platform) {}

    public function me(Request $request): JsonResponse
    {
        $administrator = $this->administrator($request);
        if ($administrator === null) {
            return $this->forbidden();
        }
        $user = $request->user();

        return $this->json([
            'name' => (string) $user->name,
            'tier' => (string) $administrator->tier,
            'tier_label' => self::TIER_LABELS[$administrator->tier] ?? (string) $administrator->tier,
            'permissions' => $this->platform->permissions($user),
            'has_company_access' => \App\Models\CompanyMembership::authorizedFor((string) $user->id)->exists(),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $administrator = $this->administrator($request);
        if ($administrator === null) {
            return $this->forbidden();
        }
        $permissions = $this->platform->permissions($request->user());
        $body = ['generated_at' => now()->toIso8601String()];

        if (in_array(PlatformPermission::COMPANIES_VIEW, $permissions, true)) {
            $byStatus = Company::query()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
            $body['companies'] = [
                'total' => (int) $byStatus->sum(),
                'pending' => (int) ($byStatus[Company::STATUS_PENDING] ?? 0),
                'active' => (int) ($byStatus[Company::STATUS_ACTIVE] ?? 0),
                'suspended' => (int) ($byStatus[Company::STATUS_SUSPENDED] ?? 0),
                'withdrawn' => (int) ($byStatus[Company::STATUS_WITHDRAWN] ?? 0),
                'employees' => (int) DB::table('employees')->count(),
                'active_memberships' => (int) DB::table('company_memberships')->where('status', 'active')->count(),
            ];
        }

        if (in_array(PlatformPermission::ADMINS_MANAGE, $permissions, true)) {
            $tiers = PlatformAdministrator::query()
                ->where('status', PlatformAdministrator::STATUS_ACTIVE)
                ->select('tier', DB::raw('count(*) as total'))
                ->groupBy('tier')
                ->pluck('total', 'tier');
            $body['administrators'] = array_map(
                fn (string $tier): array => ['tier' => $tier, 'label' => self::TIER_LABELS[$tier], 'active' => (int) ($tiers[$tier] ?? 0)],
                PlatformPermission::TIERS,
            );
        }

        if (in_array(PlatformPermission::AUDIT_READ, $permissions, true)) {
            $body['recent_audit'] = PlatformAuditEvent::query()
                ->orderByDesc('acted_at')
                ->orderByDesc('id')
                ->limit(8)
                ->get(['id', 'action_kind', 'subject_kind', 'source', 'acted_at'])
                ->map(fn (PlatformAuditEvent $event): array => [
                    'id' => (string) $event->id,
                    'action_kind' => (string) $event->action_kind,
                    'subject_kind' => (string) $event->subject_kind,
                    'source' => (string) $event->source,
                    'acted_at' => $event->acted_at?->toIso8601String(),
                ])
                ->all();
        }

        return $this->json($body);
    }

    /** Read-only company directory (route guarded by platform.companies.view). */
    public function companies(): JsonResponse
    {
        $employees = DB::table('employees')->select('company_id', DB::raw('count(*) as total'))->groupBy('company_id')->pluck('total', 'company_id');
        $memberships = DB::table('company_memberships')->where('status', 'active')
            ->select('company_id', DB::raw('count(*) as total'))->groupBy('company_id')->pluck('total', 'company_id');

        $companies = Company::query()
            ->orderBy('company_name')
            ->get(['id', 'company_name', 'company_code', 'status', 'created_at'])
            ->map(fn (Company $company): array => [
                'id' => (string) $company->id,
                'name' => (string) $company->company_name,
                'code' => $company->company_code,
                'status' => (string) $company->status,
                'employees' => (int) ($employees[(string) $company->id] ?? 0),
                'active_memberships' => (int) ($memberships[(string) $company->id] ?? 0),
                'created_at' => $company->created_at?->toIso8601String(),
            ])
            ->all();

        return $this->json(['companies' => $companies]);
    }

    private function administrator(Request $request): ?PlatformAdministrator
    {
        $user = $request->user();

        return $user === null ? null : $this->platform->administrator($user);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'This account is not an active platform administrator.'], 403)
            ->header('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store');
    }
}
