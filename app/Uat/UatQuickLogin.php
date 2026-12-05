<?php

declare(strict_types=1);

namespace App\Uat;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;

/**
 * Fixed operational UAT persona foundation.
 *
 * This service does not authenticate users, register routes,
 * create sessions, modify permissions or enable quick login.
 *
 * Live resolution remains disabled until the dedicated
 * environment guard and eligibility checks are implemented.
 */
final class UatQuickLogin
{
    public const HR_MANAGER = 'hr_manager';

    private const HR_MANAGER_EMAIL = 'uat-hr-admin@example.test';

    private const HR_MANAGER_COMPANY = '01M55ARSBX4G7J9YV0HCXQJB7E';

    private const HR_MANAGER_EMPLOYEE = '01M8GGZD93AASP29E33NXQRVRZ';

    /**
     * M2 (D-LOCAL-03): existing Demo HR Administrator with exactly four company
     * memberships (Pro-edge Associates Ltd., Viyellatex Group, UAT Company A, UAT Company B).
     * Fixed server-side definition; never created, widened or changed here.
     */
    public const DEMO_HR_ADMIN = 'demo_hr_admin';

    private const DEMO_HR_ADMIN_EMAIL = 'demo-hr@example.test';

    private const DEMO_HR_ADMIN_COMPANIES = [
        '01M8YBYG0DP9JZPVCR4PZJBR4M',
        '01M8YBYG0F5MJYRN9QYZ2QRTWD',
        '01M55ARSBX4G7J9YV0HCXQJB7E',
        '01M55ARSC81JRC3K8BH0B9V8EX',
    ];

    /**
     * M3-B (D-PLAT-03): synthetic local platform accounts. Platform personas have no company
     * membership or company grant at all (D-PLAT-02); they open the platform workspace.
     * The Platform HR Admin is deliberately not a quick-login persona (regular login only).
     */
    public const SUPER_ADMIN = 'super_admin';

    public const PLATFORM_ADMIN = 'platform_admin';

    /** persona => [email, tier, exact delegated grants] */
    private const PLATFORM_ACCOUNTS = [
        self::SUPER_ADMIN => ['platform-super@example.test', \App\Platform\PlatformPermission::TIER_SUPER_ADMIN, []],
        self::PLATFORM_ADMIN => ['platform-admin@example.test', \App\Platform\PlatformPermission::TIER_PLATFORM_ADMIN, [
            \App\Platform\PlatformPermission::COMPANIES_VIEW,
            \App\Platform\PlatformPermission::COMPANIES_ONBOARD,
            \App\Platform\PlatformPermission::COMPANIES_ACTIVATE,
            \App\Platform\PlatformPermission::AUDIT_READ,
        ]],
    ];

    /** Company-scoped grant tables a platform persona must not appear in. */
    private const COMPANY_GRANT_TABLES = [
        'company_memberships',
        'attendance_payroll_action_grants',
        'punch_recording_writers',
        'leave_position_writers',
        'leave_request_submitters',
        'leave_approvers',
        'leave_cancellation_reviewers',
        'leave_balance_confirmers',
    ];

    public const PLATFORM_PERSONAS = [self::SUPER_ADMIN, self::PLATFORM_ADMIN];

    /** Every persona the operational UAT quick-login panel may offer. */
    public const PERSONAS = [self::HR_MANAGER, self::DEMO_HR_ADMIN, self::SUPER_ADMIN, self::PLATFORM_ADMIN];

    public static function isPlatformPersona(string $persona): bool
    {
        return in_array($persona, self::PLATFORM_PERSONAS, true);
    }

    /**
     * Resolve only explicitly supported persona definitions.
     *
     * These definitions are server-side configuration,
     * not proof of live account eligibility.
     *
     * @return array{email: string, company_ids: list<string>}|null
     */
    public function personaDefinition(string $persona): ?array
    {
        return match ($persona) {
            self::HR_MANAGER => [
                'email' => self::HR_MANAGER_EMAIL,
                'company_ids' => [self::HR_MANAGER_COMPANY],
            ],
            self::DEMO_HR_ADMIN => [
                'email' => self::DEMO_HR_ADMIN_EMAIL,
                'company_ids' => self::DEMO_HR_ADMIN_COMPANIES,
            ],
            self::SUPER_ADMIN, self::PLATFORM_ADMIN => [
                'email' => self::PLATFORM_ACCOUNTS[$persona][0],
                'company_ids' => [],
            ],
            default => null,
        };
    }

    /**
     * Fail closed until operational UAT security integration
     * and live account eligibility have been verified.
     */
    /**
     * Route registration must never query the database.
     * Full runtime and account checks belong to the request.
     */
    public function registersRoute(): bool
    {
        return $this->dedicatedEnablementEligible();
    }

    public function enabled(): bool
    {
        return $this->dedicatedEnablementEligible()
            && $this->runtimeEligible();
    }

    /**
     * Read-only readiness check for the canonical UAT login page.
     * POST authentication independently repeats all security checks.
     */
    public function hrManagerReady(
        \Illuminate\Http\Request $request
    ): bool {
        return $this->personaReady(self::HR_MANAGER, $request);
    }

    public function personaReady(
        string $persona,
        \Illuminate\Http\Request $request
    ): bool {
        if (! in_array($persona, self::PERSONAS, true)) {
            return false;
        }

        try {
            $host = $request->headers->get('host');
            if (! $request->isMethod('GET')
                || ! is_string($host)
                || ! array_key_exists($host, self::allowedOrigins())
                || $request->server('REMOTE_ADDR') !== '127.0.0.1'
                || ! $this->enabled()
            ) {
                return false;
            }

            return $this->eligible($persona) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{user: User, companies: list<Company>, platform_administrator?: \App\Models\PlatformAdministrator}|null
     */
    public function resolve(
        string $persona,
        ?\Illuminate\Http\Request $request = null
    ): ?array {
        if (! in_array($persona, self::PERSONAS, true) || $request === null) {
            return null;
        }

        if (! $this->securityEligible($request)) {
            return null;
        }

        try {
            return $this->eligible($persona);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{user: User, companies: list<Company>}|null
     */
    private function eligible(string $persona): ?array
    {
        if ($persona === self::HR_MANAGER) {
            $account = $this->eligibleHrManager();

            return $account === null ? null : ['user' => $account['user'], 'companies' => [$account['company']]];
        }

        if (self::isPlatformPersona($persona)) {
            return $this->eligiblePlatformAccount($persona);
        }

        return $persona === self::DEMO_HR_ADMIN ? $this->eligibleDemoHrAdmin() : null;
    }

    /**
     * M3-B: exact live eligibility of a synthetic platform account: one user with the fixed
     * email, an ACTIVE platform administrator record of exactly the fixed tier, exactly the
     * fixed delegated grants, and no company membership or company grant of any kind.
     * Fail closed; never creates, widens or changes anything.
     *
     * @return array{user: User, companies: list<Company>, platform_administrator: \App\Models\PlatformAdministrator}|null
     */
    private function eligiblePlatformAccount(string $persona): ?array
    {
        [$email, $tier, $grants] = self::PLATFORM_ACCOUNTS[$persona];

        $users = User::query()->where('email', $email)->limit(2)->get();
        if ($users->count() !== 1) {
            return null;
        }
        $user = $users->first();
        $userId = (string) $user->id;

        $administrators = \App\Models\PlatformAdministrator::query()->where('user_id', $userId)->limit(2)->get();
        if ($administrators->count() !== 1) {
            return null;
        }
        $administrator = $administrators->first();
        if ($administrator->tier !== $tier || $administrator->status !== \App\Models\PlatformAdministrator::STATUS_ACTIVE) {
            return null;
        }

        $actual = \App\Models\PlatformPermissionGrant::query()
            ->where('platform_administrator_id', $administrator->id)
            ->pluck('permission_key')
            ->map(fn ($key): string => (string) $key)
            ->sort(SORT_STRING)
            ->values()
            ->all();
        $expected = $grants;
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            return null;
        }

        foreach (self::COMPANY_GRANT_TABLES as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->where('user_id', $userId)->exists()) {
                return null;
            }
        }

        return ['user' => $user, 'companies' => [], 'platform_administrator' => $administrator];
    }

    /**
     * Exact live eligibility of the Demo HR Administrator: four active memberships in the
     * four fixed active companies, the exact existing permission rows and nothing more.
     * Does not authenticate or change permissions.
     *
     * @return array{user: User, companies: list<Company>}|null
     */
    private function eligibleDemoHrAdmin(): ?array
    {
        $users = User::query()->where('email', self::DEMO_HR_ADMIN_EMAIL)->limit(2)->get();
        if ($users->count() !== 1) {
            return null;
        }
        $user = $users->first();
        $userId = (string) $user->id;

        $companies = Company::query()
            ->whereIn('id', self::DEMO_HR_ADMIN_COMPANIES)
            ->where('status', 'Active')
            ->orderBy('company_name')
            ->limit(count(self::DEMO_HR_ADMIN_COMPANIES) + 1)
            ->get();
        if ($companies->count() !== count(self::DEMO_HR_ADMIN_COMPANIES)) {
            return null;
        }

        $memberships = CompanyMembership::query()->where('user_id', $userId)->get();
        if ($memberships->count() !== count(self::DEMO_HR_ADMIN_COMPANIES)) {
            return null;
        }
        foreach ($memberships as $membership) {
            if (! in_array((string) $membership->company_id, self::DEMO_HR_ADMIN_COMPANIES, true)
                || $membership->status !== 'active'
                || ! $membership->can_manage_employees
                || $membership->can_manage_organization_masters
                || $membership->employee_id !== null
            ) {
                return null;
            }
        }
        if ($memberships->pluck('company_id')->map(fn ($id): string => (string) $id)->unique()->count() !== count(self::DEMO_HR_ADMIN_COMPANIES)) {
            return null;
        }

        $expected = [];
        foreach (self::DEMO_HR_ADMIN_COMPANIES as $companyId) {
            $expected[] = $companyId.'|manage_attendance_setup';
        }
        sort($expected, SORT_STRING);
        $actual = \Illuminate\Support\Facades\DB::table('attendance_payroll_action_grants')
            ->where('user_id', $userId)
            ->get(['company_id', 'action_key'])
            ->map(fn ($row): string => (string) $row->company_id.'|'.(string) $row->action_key)
            ->sort(SORT_STRING)
            ->values()
            ->all();
        if ($actual !== $expected) {
            return null;
        }

        $writers = \Illuminate\Support\Facades\DB::table('punch_recording_writers')
            ->where('user_id', $userId)
            ->pluck('company_id')
            ->map(fn ($id): string => (string) $id)
            ->sort(SORT_STRING)
            ->values()
            ->all();
        $fixed = self::DEMO_HR_ADMIN_COMPANIES;
        sort($fixed, SORT_STRING);
        if ($writers !== $fixed) {
            return null;
        }

        foreach (['leave_position_writers', 'leave_request_submitters', 'leave_approvers', 'leave_cancellation_reviewers', 'leave_balance_confirmers'] as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->where('user_id', $userId)->exists()) {
                return null;
            }
        }

        return ['user' => $user, 'companies' => $companies->values()->all()];
    }

    /**
     * Internal eligibility lookup for the fixed HR Manager persona.
     *
     * Must not be called before operational UAT security validation.
     * Does not authenticate or change permissions.
     *
     * @return array{user: User, company: Company, membership: CompanyMembership}|null
     */
    private function eligibleHrManager(): ?array
    {
        $users = User::query()
            ->where('email', self::HR_MANAGER_EMAIL)
            ->limit(2)
            ->get();

        if ($users->count() !== 1) {
            return null;
        }

        $user = $users->first();

        $companies = Company::query()
            ->where('id', self::HR_MANAGER_COMPANY)
            ->whereNull('company_code')->whereNull('source_system')
            ->where('status', 'Active')
            ->limit(2)
            ->get();

        if ($companies->count() !== 1) {
            return null;
        }

        $company = $companies->first();

        $memberships = CompanyMembership::query()
            ->where('user_id', $user->id)
            ->get();

        // Initial quick access supports a single-company persona only.
        if ($memberships->count() !== 1) {
            return null;
        }

        $membership = $memberships->first();

        if ((string) $membership->company_id !== (string) $company->id
            || $membership->status !== 'active'
            || (string) $membership->employee_id !== self::HR_MANAGER_EMPLOYEE
            || ! $membership->can_manage_employees
            || ! $membership->can_manage_organization_masters
        ) {
            return null;
        }

        if (! $this->hasRequiredGrants(
            (string) $user->id,
            (string) $company->id
        )) {
            return null;
        }

        return [
            'user' => $user,
            'company' => $company,
            'membership' => $membership,
        ];
    }


    /**
     * Validate the existing operational UAT security boundary.
     *
     * Passing this check alone does not enable quick login.
     * Dedicated enablement and request-origin checks are
     * separate mandatory prerequisites.
     */
    private function runtimeEligible(): bool
    {
        try {
            if (! app()->environment(UatRuntimeGuard::APP_ENV)) {
                return false;
            }

            if (UatRuntimeGuard::flagState() !== 'on') {
                return false;
            }

            if (! UatRuntimeGuard::configuredForUatDatabase()) {
                return false;
            }

            return app(UatRuntimeGuard::class)->refusals() === [];
        } catch (\Throwable) {
            return false;
        }
    }


    /**
     * Verify existing HR Manager permissions.
     * Never create or modify permission grants.
     */
    private function hasRequiredGrants(
        string $userId,
        string $companyId
    ): bool {
        try {
            $actions = \Illuminate\Support\Facades\DB::table(
                'attendance_payroll_action_grants'
            )
                ->where('user_id', $userId)
                ->get(['company_id', 'action_key']);

            $actual = [];

            foreach ($actions as $action) {
                if ((string) $action->company_id !== $companyId) {
                    return false;
                }

                $actual[] = (string) $action->action_key;
            }

            sort($actual, SORT_STRING);

            $expected = [
                'consume_attendance_handoff',
                'finalize_attendance_period',
                'handoff_attendance_period',
                'manage_attendance_setup',
                'manage_payroll_policy',
                'manage_roster',
                'manage_salary_structure',
                'reopen_attendance_period',
                'resolve_attendance_leave_conflict',
                'review_missing_punch',
            ];

            if ($actual !== $expected) {
                return false;
            }

            $requiredTables = [
                'leave_position_writers',
                'leave_request_submitters',
                'punch_recording_writers',
                'leave_approvers',
                'leave_cancellation_reviewers',
            ];

            foreach ($requiredTables as $table) {
                $rows = \Illuminate\Support\Facades\DB::table($table)
                    ->where('user_id', $userId)
                    ->get(['company_id']);

                if ($rows->count() !== 1) {
                    return false;
                }

                if ((string) $rows->first()->company_id !== $companyId) {
                    return false;
                }
            }

            $prohibitedTables = [
                'leave_balance_confirmers',
            ];

            foreach ($prohibitedTables as $table) {
                if (\Illuminate\Support\Facades\DB::table($table)
                    ->where('user_id', $userId)
                    ->exists()) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }


    /**
     * Dedicated operational UAT quick-login flag.
     * Never reuse the test-database demo-login flag.
     */
    public const ENABLE_FLAG = 'HRMS_UAT_QUICK_LOGIN';

    /**
     * Only the canonical operational UAT frontend is
     * eligible for initial quick-login integration.
     */
    private const ALLOWED_ORIGIN = 'http://127.0.0.1:8784';

    private const ALLOWED_HOST = '127.0.0.1:8784';

    /**
     * M1-COMMON-ACCESS (D-LOCAL-01): exact Host header => exact Origin pairs.
     *
     * Always the canonical loopback frontend. Extra local-development origins come
     * only from config('uat.local_origins') (set by the guarded UAT launcher) and are
     * accepted only as https://<hostname> without port, path, user info or IP literal,
     * and only while the hostname resolves to 127.0.0.1. Any malformed or non-loopback
     * value drops every extra origin (fail closed). REMOTE_ADDR, CSRF, the dedicated
     * flag and the guarded runtime are still checked separately.
     *
     * @param  (callable(string): string)|null  $resolve
     * @return array<string, string>
     */
    public static function allowedOrigins(?string $configured = null, ?callable $resolve = null): array
    {
        $canonical = [self::ALLOWED_HOST => self::ALLOWED_ORIGIN];

        try {
            $configured ??= (string) config('uat.local_origins', '');
            $resolve ??= static fn (string $host): string => gethostbyname($host);
            $allowed = $canonical;
            $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

            foreach (explode(',', $configured) as $origin) {
                $origin = trim($origin);
                if ($origin === '') {
                    continue;
                }

                if (strlen($origin) > 200
                    || preg_match('/^https:\/\/((?:'.$label.'\.)+[a-z][a-z0-9-]*[a-z0-9])$/D', $origin, $match) !== 1
                    || $resolve($match[1]) !== '127.0.0.1'
                ) {
                    return $canonical;
                }

                $allowed[$match[1]] = $origin;
            }

            return $allowed;
        } catch (\Throwable) {
            return $canonical;
        }
    }

    /**
     * Require explicit configuration and process enablement.
     * Missing, malformed or conflicting values are rejected.
     */
    private function dedicatedEnablementEligible(): bool
    {
        try {
            if (! app()->environment(UatRuntimeGuard::APP_ENV)) {
                return false;
            }

            if (config('uat.quick_login') !== true) {
                return false;
            }

            $values = [
                $_ENV[self::ENABLE_FLAG] ?? null,
                $_SERVER[self::ENABLE_FLAG] ?? null,
                getenv(self::ENABLE_FLAG),
            ];

            $present = array_values(array_filter(
                $values,
                static fn ($value): bool =>
                    $value !== null && $value !== false
            ));

            if ($present === []) {
                return false;
            }

            foreach ($present as $value) {
                if ($value !== '1') {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Strict initial request boundary.
     *
     * The future controller must supply the actual request,
     * not caller-provided host or origin form fields.
     */
    private function requestEligible(
        \Illuminate\Http\Request $request
    ): bool {
        try {
            if (! $request->isMethod('POST')) {
                return false;
            }

            $host = $request->headers->get('host');
            $allowed = self::allowedOrigins();
            if (! is_string($host) || ! array_key_exists($host, $allowed)) {
                return false;
            }

            if ($request->headers->get('origin') !== $allowed[$host]) {
                return false;
            }

            if ($request->server('REMOTE_ADDR') !== '127.0.0.1') {
                return false;
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Combined security prerequisites.
     *
     * Not an authentication decision. Account and portal
     * eligibility must also be verified before authentication.
     */
    private function securityEligible(
        \Illuminate\Http\Request $request
    ): bool {
        return $this->dedicatedEnablementEligible()
            && $this->requestEligible($request)
            && $this->runtimeEligible();
    }

}
