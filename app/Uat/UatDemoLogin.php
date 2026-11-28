<?php

namespace App\Uat;

use App\Console\LocalTestDatabaseGuard;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * UAT-LOGIN-01: password-free sign-in for the Phase 1 UAT accounts, for local
 * browser UAT against the local test database only.
 *
 * The gate needs ALL of: APP_ENV local or testing; config uat.demo_login; the
 * process flag HRMS_UAT_DEMO_LOGIN=1; the test-server flag
 * HRMS_TEST_DATABASE_ONLY=1; and a live PostgreSQL connection that
 * LocalTestDatabaseGuard accepts (proedge_new_hrms_test on 127.0.0.1:5432),
 * queried from the database on every check rather than taken from config.
 *
 * Only server-resolved accounts are eligible: a uat.*@example.test user whose
 * every membership is in a source_system=uat_phase1 company, signing in to an
 * active UAT company where that membership is active. No password is read,
 * stored or shown, and no permission is added: the role description is
 * derived from the account's existing flags and grants.
 */
final class UatDemoLogin
{
    public const FLAG = 'HRMS_UAT_DEMO_LOGIN';

    public const TEST_SERVER_FLAG = 'HRMS_TEST_DATABASE_ONLY';

    public const DATABASE_PORT = 5432;

    public const DEFAULT_WORKSPACE = '/session/my-roster';

    /**
     * Grant label => workspace, in priority order; the first held grant decides the landing page.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const WORKSPACES = [
        ['attendance:'.AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, '/session/attendance/setup'],
        ['attendance:'.AttendancePayrollActionGrant::MANAGE_ROSTER, '/session/shift-roster/roster'],
        ['attendance:'.AttendancePayrollActionGrant::FINALIZE_PERIOD, '/session/attendance/periods'],
        ['attendance:'.AttendancePayrollActionGrant::HANDOFF_PERIOD, '/session/attendance/periods'],
        ['attendance:'.AttendancePayrollActionGrant::CONSUME_HANDOFF, '/session/attendance/periods'],
        ['leave_approver', '/session/leave/approvals'],
        ['leave_cancellation_reviewer', '/session/leave/approvals'],
        ['leave_balance_confirmer', '/session/leave/hr'],
        ['leave_position_writer', '/session/leave/hr'],
        ['punch_recording_writer', '/session/attendance/dashboard'],
        ['attendance:'.AttendancePayrollActionGrant::REVIEW_MISSING_PUNCH, '/session/attendance/dashboard'],
        ['flag:manage_employees', '/employees'],
    ];

    /** @var array<string, string> */
    private const LABELS = [
        'flag:manage_employees' => 'Employees',
        'flag:manage_organization_masters' => 'Organization masters',
        'attendance:manage_attendance_setup' => 'Attendance Setup',
        'attendance:manage_roster' => 'Shift & Roster',
        'attendance:finalize_attendance_period' => 'Finalize attendance periods',
        'attendance:reopen_attendance_period' => 'Reopen attendance periods',
        'attendance:handoff_attendance_period' => 'Payroll handoff',
        'attendance:consume_attendance_handoff' => 'Payroll intake',
        'attendance:review_missing_punch' => 'Missing-punch review',
        'attendance:resolve_attendance_leave_conflict' => 'Attendance-leave conflicts',
        'attendance:approve_initial_employment_facts' => 'Initial department approvals',
        'punch_recording_writer' => 'Punch recording',
        'leave_position_writer' => 'Leave positions',
        'leave_balance_confirmer' => 'Leave balance confirmation',
        'leave_request_submitter' => 'Leave requests',
        'leave_cancellation_reviewer' => 'Leave cancellations',
        'leave_approver' => 'Leave approval',
    ];

    /** @var array<string, string> */
    private const GRANT_TABLES = [
        'punch_recording_writer' => 'punch_recording_writers',
        'leave_position_writer' => 'leave_position_writers',
        'leave_balance_confirmer' => 'leave_balance_confirmers',
        'leave_request_submitter' => 'leave_request_submitters',
        'leave_cancellation_reviewer' => 'leave_cancellation_reviewers',
        'leave_approver' => 'leave_approvers',
    ];

    /**
     * Whether POST /uat-demo-login is registered at all, decided when routes
     * load: only in a local server process started with --uat-demo-login (or
     * under unit tests). Elsewhere the route does not exist, so every request,
     * with or without a CSRF token, gets 404. enabled() still re-checks every
     * gate condition, including the live database, on each request.
     */
    public static function registersRoute(): bool
    {
        if (app()->runningUnitTests()) {
            return true;
        }
        $flag = $_ENV[self::FLAG] ?? $_SERVER[self::FLAG] ?? getenv(self::FLAG);

        return app()->environment('local') && config('uat.demo_login') === true && $flag === '1';
    }

    /**
     * True only when every gate condition holds. Evaluated on each call.
     */
    public function enabled(): bool
    {
        if (! app()->environment(['local', 'testing'])) {
            return false;
        }
        if (config('uat.demo_login') !== true) {
            return false;
        }
        if ($this->processFlag(self::FLAG) !== '1' || $this->processFlag(self::TEST_SERVER_FLAG) !== '1') {
            return false;
        }
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }
        try {
            $meta = $connection->selectOne('SELECT current_database() AS db, inet_server_addr()::text AS addr, inet_server_port() AS port');
        } catch (\Throwable) {
            return false;
        }

        return $meta !== null
            && LocalTestDatabaseGuard::accepts($meta->db ?? null, isset($meta->addr) ? (string) $meta->addr : null)
            && (int) ($meta->port ?? 0) === self::DATABASE_PORT;
    }

    /**
     * Eligible accounts for the sign-in panel, grouped by UAT company. No
     * password or credential data is ever included.
     *
     * @return list<array{company_id: string, company_code: ?string, company_name: string, accounts: list<array{user_id: string, name: string, email: string, role: string, workspace: string}>}>
     */
    public function accounts(): array
    {
        $groups = [];
        foreach ($this->uatCompanies()->get() as $company) {
            $accounts = [];
            $memberships = CompanyMembership::query()
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->get(['user_id']);
            foreach ($memberships as $membership) {
                $account = $this->eligibleAccount((string) $membership->user_id, (string) $company->id);
                if ($account !== null) {
                    $accounts[] = [
                        'user_id' => (string) $account['user']->id,
                        'name' => (string) $account['user']->name,
                        'email' => (string) $account['user']->email,
                        'role' => $account['role'],
                        'workspace' => $account['workspace'],
                    ];
                }
            }
            usort($accounts, fn (array $a, array $b): int => [$a['name'], $a['email']] <=> [$b['name'], $b['email']]);
            $groups[] = [
                'company_id' => (string) $company->id,
                'company_code' => $company->getAttribute('company_code'),
                'company_name' => (string) $company->company_name,
                'accounts' => $accounts,
            ];
        }

        return $groups;
    }

    /**
     * The verified account for a sign-in, or null when the user is not an
     * eligible Phase 1 UAT account with an active membership in that active
     * UAT company.
     *
     * @return array{user: User, company: Company, role: string, workspace: string}|null
     */
    public function eligibleAccount(string $userId, string $companyId): ?array
    {
        $user = User::query()->whereKey($userId)->first();
        if (! $user instanceof User || preg_match(UatProvisioner::EMAIL_PATTERN, strtolower((string) $user->email)) !== 1) {
            return null;
        }
        $company = $this->uatCompanies()->whereKey($companyId)->first();
        if (! $company instanceof Company) {
            return null;
        }
        $memberships = CompanyMembership::query()->where('user_id', $user->id)->get(['company_id', 'status']);
        $uatCompanyIds = Company::query()
            ->whereIn('id', $memberships->pluck('company_id'))
            ->where('source_system', UatProvisioner::SOURCE_SYSTEM)
            ->pluck('id');
        // Every membership, active or not, must be in a UAT company.
        if ($memberships->isEmpty() || $uatCompanyIds->count() !== $memberships->pluck('company_id')->unique()->count()) {
            return null;
        }
        $active = $memberships->first(fn ($membership): bool => (string) $membership->company_id === (string) $company->id && $membership->status === 'active');
        if ($active === null) {
            return null;
        }
        $grants = $this->grants((string) $user->id, (string) $company->id);

        return [
            'user' => $user,
            'company' => $company,
            'role' => $this->describe($grants),
            'workspace' => $this->workspace($grants),
        ];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Company>
     */
    private function uatCompanies()
    {
        return Company::query()
            ->where('source_system', UatProvisioner::SOURCE_SYSTEM)
            ->where('status', 'Active')
            ->orderBy('company_code')
            ->orderBy('id');
    }

    /**
     * The account's existing flags and grants in one company, as labels keys.
     *
     * @return list<string>
     */
    private function grants(string $userId, string $companyId): array
    {
        $grants = [];
        $membership = CompanyMembership::query()->where('user_id', $userId)->where('company_id', $companyId)->first();
        if ($membership?->can_manage_employees) {
            $grants[] = 'flag:manage_employees';
        }
        if ($membership?->can_manage_organization_masters) {
            $grants[] = 'flag:manage_organization_masters';
        }
        foreach (DB::table('attendance_payroll_action_grants')->where('user_id', $userId)->where('company_id', $companyId)->orderBy('action_key')->pluck('action_key') as $action) {
            $grants[] = 'attendance:'.$action;
        }
        foreach (self::GRANT_TABLES as $key => $table) {
            if (DB::table($table)->where('user_id', $userId)->where('company_id', $companyId)->exists()) {
                $grants[] = $key;
            }
        }

        return $grants;
    }

    /**
     * @param  list<string>  $grants
     */
    private function describe(array $grants): string
    {
        $labels = array_values(array_unique(array_map(fn (string $grant): string => self::LABELS[$grant] ?? $grant, $grants)));

        return $labels === [] ? 'Employee access only (no HR permissions)' : implode(', ', $labels);
    }

    /**
     * @param  list<string>  $grants
     */
    private function workspace(array $grants): string
    {
        foreach (self::WORKSPACES as [$grant, $path]) {
            if (in_array($grant, $grants, true)) {
                return $path;
            }
        }

        return self::DEFAULT_WORKSPACE;
    }

    private function processFlag(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }
}
