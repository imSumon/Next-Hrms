<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\User;
use App\Platform\PlatformAuthority;
use App\Platform\PlatformAuthorizationException;
use App\Platform\PlatformPermission;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * M3-C: platform management API. Every write goes through PlatformAuthority, which
 * re-checks the actor's current platform permission inside the transaction and writes
 * the audit rows in the same transaction; this controller only validates input and maps
 * refusals (403 not authorized, 422 refused, 404 unknown). Routes are additionally guarded
 * by RequirePlatformPermission. Nothing here binds a company context.
 */
class PlatformManagementController extends Controller
{
    /** Values the audit viewer may show; everything else is redacted (UI never sees it). */
    private const AUDIT_VISIBLE_KEYS = [
        'status', 'tier', 'permission', 'user_id', 'company_id', 'company_name', 'company_code',
        'can_manage_employees', 'can_manage_organization_masters', 'persona', 'workspace',
        'company_selection', 'outcome', 'operation', 'authorized_via',
    ];

    private const AUDIT_PER_PAGE = 25;

    public function __construct(private PlatformAuthority $platform) {}

    // ----- Companies -------------------------------------------------------------------

    public function onboardCompany(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_name' => ['required', 'string', 'max:200'],
            'company_code' => ['nullable', 'string', 'max:30'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $input): JsonResponse {
            $company = $this->platform->onboardCompany($request->user(), $input['company_name'], $input['company_code'] ?? null, $input['reason']);

            return $this->json(['id' => (string) $company->id, 'status' => (string) $company->status], 201);
        });
    }

    public function companyStatus(Request $request, string $company): JsonResponse
    {
        $input = $request->validate([
            'status' => ['required', 'string', 'in:Active,Suspended'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $company, $input): JsonResponse {
            $updated = $this->platform->setCompanyStatus($request->user(), Company::query()->findOrFail($company), $input['status'], $input['reason']);

            return $this->json(['id' => (string) $updated->id, 'status' => (string) $updated->status]);
        });
    }

    // ----- Company access (platform.security.manage) ------------------------------------

    public function memberships(string $company): JsonResponse
    {
        $record = Company::query()->find($company);
        if ($record === null) {
            return $this->json(['message' => 'Unknown company.'], 404);
        }
        $rows = CompanyMembership::query()
            ->join('users', 'users.id', '=', 'company_memberships.user_id')
            ->where('company_memberships.company_id', $record->id)
            ->orderBy('users.name')
            ->get(['company_memberships.id', 'company_memberships.user_id', 'company_memberships.status', 'company_memberships.can_manage_employees',
                'company_memberships.can_manage_organization_masters', 'company_memberships.updated_at', 'users.name', 'users.email'])
            ->map(fn (CompanyMembership $row): array => [
                'id' => (string) $row->id,
                'user_id' => (string) $row->user_id,
                'name' => (string) $row->getAttribute('name'),
                'email' => (string) $row->getAttribute('email'),
                'status' => (string) $row->status,
                'can_manage_employees' => (bool) $row->can_manage_employees,
                'can_manage_organization_masters' => (bool) $row->can_manage_organization_masters,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ])->all();

        return $this->json([
            'company' => ['id' => (string) $record->id, 'name' => (string) $record->company_name, 'code' => $record->company_code, 'status' => (string) $record->status],
            'memberships' => $rows,
        ]);
    }

    public function authorizeMembership(Request $request, string $company): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'can_manage_employees' => ['required', 'boolean'],
            'can_manage_organization_masters' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $company, $input): JsonResponse {
            $membership = $this->platform->authorizeMembership(
                $request->user(),
                Company::query()->findOrFail($company),
                $this->existingUser($input['email']),
                (bool) $input['can_manage_employees'],
                (bool) $input['can_manage_organization_masters'],
                $input['reason'],
            );

            return $this->json(['id' => (string) $membership->id, 'status' => (string) $membership->status]);
        });
    }

    public function revokeMembership(Request $request, string $membership): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->attempt(function () use ($request, $membership, $input): JsonResponse {
            $updated = $this->platform->revokeMembership($request->user(), CompanyMembership::query()->findOrFail($membership), $input['reason']);

            return $this->json(['id' => (string) $updated->id, 'status' => (string) $updated->status]);
        });
    }

    // ----- Platform administrators (platform.admins.manage) -----------------------------

    public function administrators(): JsonResponse
    {
        $rows = PlatformAdministrator::query()
            ->with(['user:id,name,email', 'grants'])
            ->orderBy('created_at')
            ->get()
            ->map(fn (PlatformAdministrator $administrator): array => [
                'id' => (string) $administrator->id,
                'name' => (string) $administrator->user?->name,
                'email' => (string) $administrator->user?->email,
                'tier' => (string) $administrator->tier,
                'status' => (string) $administrator->status,
                'grants' => $administrator->grants->pluck('permission_key')->map(fn ($key): string => (string) $key)->sort()->values()->all(),
                'delegable' => PlatformPermission::DELEGABLE[$administrator->tier] ?? [],
                'appointed_at' => $administrator->created_at?->toIso8601String(),
            ])->all();

        return $this->json(['administrators' => $rows, 'tiers' => PlatformPermission::TIERS]);
    }

    public function appoint(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'tier' => ['required', 'string', 'in:'.implode(',', PlatformPermission::TIERS)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $input): JsonResponse {
            $administrator = $this->platform->appoint($request->user(), $this->existingUser($input['email']), $input['tier'], $input['reason']);

            return $this->json(['id' => (string) $administrator->id], 201);
        });
    }

    public function administratorStatus(Request $request, string $administrator): JsonResponse
    {
        $input = $request->validate([
            'status' => ['required', 'string', 'in:'.PlatformAdministrator::STATUS_ACTIVE.','.PlatformAdministrator::STATUS_INACTIVE],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $administrator, $input): JsonResponse {
            $updated = $this->platform->setStatus($request->user(), PlatformAdministrator::query()->findOrFail($administrator), $input['status'], $input['reason']);

            return $this->json(['id' => (string) $updated->id, 'status' => (string) $updated->status]);
        });
    }

    public function grant(Request $request, string $administrator): JsonResponse
    {
        $input = $request->validate([
            'permission' => ['required', 'string', 'in:'.implode(',', PlatformPermission::ALL)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $administrator, $input): JsonResponse {
            $this->platform->grant($request->user(), PlatformAdministrator::query()->findOrFail($administrator), $input['permission'], $input['reason']);

            return $this->json(['granted' => $input['permission']]);
        });
    }

    public function revoke(Request $request, string $administrator): JsonResponse
    {
        $input = $request->validate([
            'permission' => ['required', 'string', 'in:'.implode(',', PlatformPermission::ALL)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt(function () use ($request, $administrator, $input): JsonResponse {
            $this->platform->revoke($request->user(), PlatformAdministrator::query()->findOrFail($administrator), $input['permission'], $input['reason']);

            return $this->json(['revoked' => $input['permission']]);
        });
    }

    // ----- Platform audit viewer (platform.audit.read) ----------------------------------

    public function audit(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['nullable', 'string', 'in:'.implode(',', PlatformAuditEvent::ACTIONS)],
            'subject' => ['nullable', 'string', 'in:'.implode(',', PlatformAuditEvent::SUBJECTS)],
            'company_id' => ['nullable', 'string', 'max:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $query = PlatformAuditEvent::query()
            ->when($input['action'] ?? null, fn ($q, $v) => $q->where('action_kind', $v))
            ->when($input['subject'] ?? null, fn ($q, $v) => $q->where('subject_kind', $v))
            ->when($input['company_id'] ?? null, fn ($q, $v) => $q->where('company_id', $v))
            ->when($input['from'] ?? null, fn ($q, $v) => $q->where('acted_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($input['to'] ?? null, fn ($q, $v) => $q->where('acted_at', '<', Carbon::parse($v)->addDay()->startOfDay()));
        $total = (clone $query)->count();
        $page = (int) ($input['page'] ?? 1);
        $events = $query->orderByDesc('acted_at')->orderByDesc('id')
            ->forPage($page, self::AUDIT_PER_PAGE)
            ->get();

        $actors = User::query()->whereIn('id', $events->pluck('acting_user_id')->filter()->unique()->values())->pluck('name', 'id');
        $companies = Company::query()->orderBy('company_name')->get(['id', 'company_name']);
        $companyNames = $companies->pluck('company_name', 'id');

        return $this->json([
            'events' => $events->map(fn (PlatformAuditEvent $event): array => [
                'id' => (string) $event->id,
                'acted_at' => $event->acted_at?->toIso8601String(),
                'action_kind' => (string) $event->action_kind,
                'subject_kind' => (string) $event->subject_kind,
                'subject_id' => (string) $event->subject_id,
                'company' => $event->company_id === null ? null : ($companyNames[$event->company_id] ?? (string) $event->company_id),
                'actor' => $event->acting_user_id === null ? 'Console / database owner' : ($actors[$event->acting_user_id] ?? 'Unknown user'),
                'source' => (string) $event->source,
                'reason' => $event->reason,
                'previous_value' => self::redact($event->previous_value),
                'new_value' => self::redact($event->new_value),
            ])->all(),
            'page' => $page,
            'per_page' => self::AUDIT_PER_PAGE,
            'total' => $total,
            'filters' => [
                'actions' => PlatformAuditEvent::ACTIONS,
                'subjects' => PlatformAuditEvent::SUBJECTS,
                'companies' => $companies->map(fn (Company $c): array => ['id' => (string) $c->id, 'name' => (string) $c->company_name])->all(),
            ],
        ]);
    }

    /**
     * Allow-list redaction for audit values: only known, non-sensitive keys are shown.
     * Console provenance keeps only the command; OS account, host, database role and
     * any unknown key are replaced by "[redacted]". Never returns passwords or hashes
     * (none are stored), and never returns nested unknown structures.
     *
     * @return array<string, mixed>|null
     */
    public static function redact(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if ($key === 'console' && is_array($item)) {
                $out['console'] = ['command' => is_string($item['command'] ?? null) ? $item['command'] : '[redacted]'];
            } elseif (in_array($key, self::AUDIT_VISIBLE_KEYS, true) && (is_scalar($item) || $item === null)) {
                $out[$key] = $item;
            } else {
                $out[(string) $key] = '[redacted]';
            }
        }

        return $out;
    }

    // ----- helpers ----------------------------------------------------------------------

    private function existingUser(string $email): User
    {
        $users = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();
        if ($users->count() !== 1) {
            throw new RuntimeException('No single existing user has that email. M3-C never creates users. Nothing was changed.');
        }

        return $users->first();
    }

    private function attempt(Closure $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (PlatformAuthorizationException $exception) {
            return $this->json(['message' => $exception->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return $this->json(['message' => 'The record was not found.'], 404);
        } catch (QueryException $exception) {
            // Fail closed without exposing SQL (e.g. missing database privilege): the
            // transaction was rolled back; the detail goes to the server log only.
            report($exception);

            return $this->json(['message' => 'The operation was refused by the database. Nothing was changed.'], 503);
        } catch (RuntimeException $exception) {
            return $this->json(['message' => $exception->getMessage()], 422);
        }
    }

    /** @param array<string, mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
