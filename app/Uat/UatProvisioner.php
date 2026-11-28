<?php

namespace App\Uat;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\LeaveApprovalSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local-only provisioning of the Phase 1 UAT companies, users, memberships,
 * scoped grants and attendance policy fields from a credential-free manifest.
 * It never touches a company that is not a UAT company, refuses existing real
 * users, previews by default, audits every write with the operator and reason,
 * and verifies that every non-UAT company, membership, grant and policy is
 * unchanged before it commits.
 */
class UatProvisioner
{
    public const SOURCE_SYSTEM = 'uat_phase1';

    /**
     * @var list<string>
     */
    public const COMPANY_CODES = ['UAT-ATL', 'UAT-ISO'];

    /**
     * @var list<string>
     */
    public const DATABASES = ['proedge_new_hrms', 'proedge_new_hrms_test'];

    /**
     * @var list<string>
     */
    public const ENVIRONMENTS = ['local', 'testing'];

    public const EMAIL_PATTERN = '/^uat\.[a-z0-9][a-z0-9.\-]*@example\.test$/';

    /**
     * @var list<string>
     */
    public const POLICY_FIELDS = ['non_working_status_code', 'non_working_attended_status_code', 'correction_fields', 'missing_punch_requests'];

    public const ACTION_COMPANY = 'uat_company_provisioned';

    public const ACTION_USER = 'uat_user_provisioned';

    public const ACTION_MEMBERSHIP = 'uat_membership_provisioned';

    public const ACTION_FLAG = 'uat_membership_flag_granted';

    public const ACTION_GRANT = 'uat_grant_provisioned';

    public const ACTION_APPROVAL_LEVELS = 'uat_leave_approval_levels_set';

    public const ACTION_POLICY_FIELDS = 'uat_attendance_policy_fields_set';

    /**
     * @var array<string, string>
     */
    private const FLAGS = [
        'manage_employees' => 'can_manage_employees',
        'manage_organization_masters' => 'can_manage_organization_masters',
    ];

    /**
     * @var array<string, string>
     */
    private const GRANT_TABLES = [
        'punch_recording_writer' => 'punch_recording_writers',
        'leave_position_writer' => 'leave_position_writers',
        'leave_balance_confirmer' => 'leave_balance_confirmers',
        'leave_request_submitter' => 'leave_request_submitters',
        'leave_cancellation_reviewer' => 'leave_cancellation_reviewers',
    ];

    /**
     * Tables whose non-UAT rows must be identical before and after a write.
     *
     * @var list<string>
     */
    private const GUARDED_COMPANY_TABLES = ['company_memberships', 'punch_recording_writers', 'attendance_payroll_action_grants', 'leave_position_writers', 'leave_balance_confirmers', 'leave_approvers', 'leave_request_submitters', 'leave_cancellation_reviewers', 'leave_approval_settings', 'attendance_policies'];

    /**
     * @param  list<string>  $allowedDatabases
     */
    public function __construct(private array $allowedDatabases = self::DATABASES) {}

    /**
     * @return string The connected database name.
     */
    public function assertTarget(): string
    {
        if (! app()->environment(self::ENVIRONMENTS)) {
            throw new RuntimeException('UAT provisioning runs only when APP_ENV is local or testing.');
        }
        $database = (string) DB::selectOne('SELECT current_database() AS name')->name;
        if (! in_array($database, $this->allowedDatabases, true)) {
            throw new RuntimeException('The connected database '.$database.' is not an allowed UAT database.');
        }

        return $database;
    }

    /**
     * @return array{source_system: string, companies: array<string, array{name: string, leave_approval_levels?: int}>, users: list<array{key: string, name: string, email: string, company: string, flags: list<string>, grants: list<string>}>, attendance_policy_fields: array<string, array<string, mixed>>}
     */
    public function loadManifest(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('The UAT manifest was not found.');
        }
        $manifest = require $path;
        if (! is_array($manifest) || ($manifest['source_system'] ?? null) !== self::SOURCE_SYSTEM) {
            throw new RuntimeException('The manifest must be a UAT manifest with source_system '.self::SOURCE_SYSTEM.'.');
        }
        array_walk_recursive($manifest, function ($value, $key): void {
            if (is_string($key) && preg_match('/pass|secret|token/i', $key)) {
                throw new RuntimeException('The manifest must not contain credentials.');
            }
        });
        $companies = $manifest['companies'] ?? [];
        if (! is_array($companies) || $companies === [] || array_diff(array_keys($companies), self::COMPANY_CODES) !== []) {
            throw new RuntimeException('The manifest may only name the companies '.implode(' and ', self::COMPANY_CODES).'.');
        }
        foreach ($companies as $code => $company) {
            $levels = $company['leave_approval_levels'] ?? null;
            if (! is_string($company['name'] ?? null) || trim($company['name']) === '' || ($levels !== null && ! in_array($levels, [1, 2], true))) {
                throw new RuntimeException('Company '.$code.' needs a name and at most 1 or 2 leave approval levels.');
            }
        }
        $emails = [];
        foreach ($manifest['users'] ?? [] as $user) {
            $email = strtolower((string) ($user['email'] ?? ''));
            if (! preg_match(self::EMAIL_PATTERN, $email) || in_array($email, $emails, true)) {
                throw new RuntimeException('Every UAT user needs a unique uat.*@example.test email; '.($email === '' ? 'one is missing' : $email.' is not allowed').'.');
            }
            $emails[] = $email;
            if (! array_key_exists((string) ($user['company'] ?? ''), $companies) || trim((string) ($user['name'] ?? '')) === '') {
                throw new RuntimeException('User '.$email.' needs a name and one of the manifest companies.');
            }
            foreach ($user['flags'] ?? [] as $flag) {
                if (! array_key_exists($flag, self::FLAGS)) {
                    throw new RuntimeException('Unknown membership flag '.$flag.'.');
                }
            }
            foreach ($user['grants'] ?? [] as $grant) {
                $this->grantTarget($grant);
            }
        }
        foreach ($manifest['attendance_policy_fields'] ?? [] as $code => $fields) {
            if (! array_key_exists($code, $companies) || array_diff(array_keys($fields), self::POLICY_FIELDS) !== []) {
                throw new RuntimeException('Attendance policy fields may only set '.implode(', ', self::POLICY_FIELDS).' on manifest companies.');
            }
        }

        return $manifest;
    }

    /**
     * Read-only plan. Refuses non-UAT companies that hold a UAT code and real
     * users that already use a manifest email.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<array{step: string, record: string, company: string, state: string}>
     */
    public function plan(array $manifest): array
    {
        $steps = [];
        $companies = [];
        foreach ($manifest['companies'] as $code => $definition) {
            $company = $this->uatCompany($code);
            $companies[$code] = $company;
            $steps[] = ['step' => 'company', 'record' => $code.' '.$definition['name'], 'company' => $code, 'state' => $company ? 'exists' : 'create'];
            if (isset($definition['leave_approval_levels'])) {
                $exists = $company && LeaveApprovalSetting::query()->where('company_id', $company->id)->exists();
                if ($exists && (int) LeaveApprovalSetting::query()->where('company_id', $company->id)->value('approval_levels') !== $definition['leave_approval_levels']) {
                    throw new RuntimeException('Company '.$code.' already has different leave approval levels. Nothing was changed.');
                }
                $steps[] = ['step' => 'leave approval levels', 'record' => (string) $definition['leave_approval_levels'], 'company' => $code, 'state' => $exists ? 'exists' : 'create'];
            }
        }
        foreach ($manifest['users'] as $definition) {
            $code = $definition['company'];
            $user = $this->uatUser($definition['email']);
            $membership = $user && $companies[$code] ? CompanyMembership::query()->where('user_id', $user->id)->where('company_id', $companies[$code]->id)->first() : null;
            $steps[] = ['step' => 'user', 'record' => $definition['key'].' '.$definition['email'], 'company' => $code, 'state' => $user ? 'exists' : 'create'];
            $steps[] = ['step' => 'membership', 'record' => $definition['key'], 'company' => $code, 'state' => $membership ? 'exists' : 'create'];
            foreach ($definition['flags'] as $flag) {
                $steps[] = ['step' => 'membership flag', 'record' => $definition['key'].' '.$flag, 'company' => $code, 'state' => $membership && $membership->getAttribute(self::FLAGS[$flag]) ? 'exists' : 'create'];
            }
            foreach ($definition['grants'] as $grant) {
                $exists = $user && $companies[$code] && $this->grantExists($grant, $companies[$code]->id, $user->id);
                $steps[] = ['step' => 'grant', 'record' => $definition['key'].' '.$grant, 'company' => $code, 'state' => $exists ? 'exists' : 'create'];
            }
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{created: int, existing: int, credentials_file: ?string, steps: list<array{step: string, record: string, company: string, state: string}>}
     */
    public function apply(array $manifest, string $operator, string $reason, string $credentialsDirectory): array
    {
        [$operator, $reason] = $this->operatorAndReason($operator, $reason);
        $steps = $this->plan($manifest);
        $created = count(array_filter($steps, fn (array $step): bool => $step['state'] === 'create'));
        if ($created === 0) {
            return ['created' => 0, 'existing' => count($steps), 'credentials_file' => null, 'steps' => $steps];
        }
        $passwords = [];
        foreach ($manifest['users'] as $definition) {
            if ($this->uatUser($definition['email']) === null) {
                $passwords[strtolower($definition['email'])] = Str::password(24);
            }
        }
        $file = $passwords === [] ? null : $this->writeCredentials($credentialsDirectory, $passwords);
        try {
            DB::transaction(function () use ($manifest, $operator, $reason, $passwords): void {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', ['uat-provisioning|'.self::SOURCE_SYSTEM]);
                $before = $this->fingerprint();
                $companies = [];
                foreach ($manifest['companies'] as $code => $definition) {
                    $companies[$code] = $this->provisionCompany($code, $definition, $operator, $reason);
                }
                foreach ($manifest['users'] as $definition) {
                    $this->provisionUser($definition, $companies[$definition['company']], $passwords, $operator, $reason);
                }
                if ($this->fingerprint() !== $before) {
                    throw new RuntimeException('A non-UAT company, membership, grant or policy changed during provisioning. Nothing was written.');
                }
            });
        } catch (\Throwable $exception) {
            if ($file !== null && is_file($file)) {
                unlink($file);
            }
            throw $exception;
        }

        return ['created' => $created, 'existing' => count($steps) - $created, 'credentials_file' => $file, 'steps' => $steps];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{company: Company, policy: AttendancePolicy, changes: array<string, array{from: mixed, to: mixed}>}
     */
    public function policyPlan(array $manifest, string $code): array
    {
        if (! in_array($code, self::COMPANY_CODES, true) || ! isset($manifest['attendance_policy_fields'][$code])) {
            throw new RuntimeException('Attendance policy fields can only be set on '.implode(' or ', self::COMPANY_CODES).' from the manifest.');
        }
        $company = $this->uatCompany($code);
        if ($company === null) {
            throw new RuntimeException('UAT company '.$code.' does not exist yet. Run hrms:uat-provision first.');
        }
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->first();
        if (! $policy instanceof AttendancePolicy) {
            throw new RuntimeException('UAT company '.$code.' has no attendance policy yet. Create it in Attendance Setup first.');
        }
        $changes = [];
        foreach ($manifest['attendance_policy_fields'][$code] as $field => $value) {
            $current = $policy->getAttribute($field);
            if ($field === 'missing_punch_requests') {
                $current = (bool) $current;
                $value = (bool) $value;
            }
            if ($current !== $value) {
                $changes[$field] = ['from' => $current, 'to' => $value];
            }
        }

        return ['company' => $company, 'policy' => $policy, 'changes' => $changes];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function applyPolicyFields(array $manifest, string $code, string $operator, string $reason): array
    {
        [$operator, $reason] = $this->operatorAndReason($operator, $reason);

        return DB::transaction(function () use ($manifest, $code, $operator, $reason): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?)::bigint)', ['uat-provisioning|'.self::SOURCE_SYSTEM]);
            $before = $this->fingerprint();
            $plan = $this->policyPlan($manifest, $code);
            if ($plan['changes'] === []) {
                return [];
            }
            $policy = AttendancePolicy::query()->whereKey($plan['policy']->id)->lockForUpdate()->firstOrFail();
            $policy->forceFill(array_map(fn (array $change): mixed => $change['to'], $plan['changes']))->save();
            $this->audit($plan['company'], AuditEvent::SUBJECT_ATTENDANCE_POLICY, (string) $policy->id, self::ACTION_POLICY_FIELDS, array_map(fn (array $change): mixed => $change['from'], $plan['changes']), array_map(fn (array $change): mixed => $change['to'], $plan['changes']), $operator, $reason);
            if ($this->fingerprint() !== $before) {
                throw new RuntimeException('A non-UAT company, membership, grant or policy changed. Nothing was written.');
            }

            return $plan['changes'];
        });
    }

    public function defaultCredentialsDirectory(): string
    {
        return dirname(base_path()).DIRECTORY_SEPARATOR.'uat-credentials';
    }

    /**
     * A hash of every non-UAT company, and of the membership, grant, approval
     * setting and attendance policy rows of non-UAT companies.
     */
    public function fingerprint(): string
    {
        $uat = 'SELECT id FROM companies WHERE source_system = ?';
        $hashes = [(string) DB::selectOne("SELECT md5(coalesce(string_agg(row_to_json(t)::text, ',' ORDER BY t.id), '')) AS h FROM companies t WHERE t.source_system IS DISTINCT FROM ?", [self::SOURCE_SYSTEM])->h];
        foreach (self::GUARDED_COMPANY_TABLES as $table) {
            $hashes[] = (string) DB::selectOne("SELECT md5(coalesce(string_agg(row_to_json(t)::text, ',' ORDER BY row_to_json(t)::text), '')) AS h FROM \"{$table}\" t WHERE t.company_id NOT IN ({$uat})", [self::SOURCE_SYSTEM])->h;
        }
        $hashes[] = (string) DB::selectOne("SELECT md5(coalesce(string_agg(row_to_json(t)::text, ',' ORDER BY t.id), '')) AS h FROM users t WHERE t.id NOT IN (SELECT m.user_id FROM company_memberships m WHERE m.company_id IN ({$uat}))", [self::SOURCE_SYSTEM])->h;

        return md5(implode('|', $hashes));
    }

    /**
     * @param  array{name: string, leave_approval_levels?: int}  $definition
     */
    private function provisionCompany(string $code, array $definition, string $operator, string $reason): Company
    {
        $company = $this->uatCompany($code);
        if ($company === null) {
            $company = new Company;
            $company->forceFill(['company_code' => $code, 'company_name' => $definition['name'], 'status' => 'Active', 'source_system' => self::SOURCE_SYSTEM, 'source_key' => self::SOURCE_SYSTEM.':'.$code])->save();
            $this->audit($company, 'company', (string) $company->id, self::ACTION_COMPANY, null, ['company_code' => $code, 'company_name' => $definition['name']], $operator, $reason);
        }
        if (isset($definition['leave_approval_levels']) && ! LeaveApprovalSetting::query()->where('company_id', $company->id)->exists()) {
            LeaveApprovalSetting::query()->create(['company_id' => $company->id, 'approval_levels' => $definition['leave_approval_levels']]);
            $this->audit($company, AuditEvent::SUBJECT_LEAVE_APPROVAL_SETTING, (string) $company->id, self::ACTION_APPROVAL_LEVELS, null, ['approval_levels' => $definition['leave_approval_levels']], $operator, $reason);
        }

        return $company;
    }

    /**
     * @param  array{key: string, name: string, email: string, company: string, flags: list<string>, grants: list<string>}  $definition
     * @param  array<string, string>  $passwords
     */
    private function provisionUser(array $definition, Company $company, array $passwords, string $operator, string $reason): void
    {
        $email = strtolower($definition['email']);
        $user = $this->uatUser($email);
        if ($user === null) {
            $user = User::query()->create(['name' => $definition['name'], 'email' => $email, 'password' => $passwords[$email]]);
            $this->audit($company, 'user', (string) $user->id, self::ACTION_USER, null, ['key' => $definition['key'], 'email' => $email], $operator, $reason);
        }
        $membership = CompanyMembership::query()->where('user_id', $user->id)->where('company_id', $company->id)->first();
        if (! $membership instanceof CompanyMembership) {
            $membership = CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active', 'can_manage_employees' => false]);
            $this->audit($company, AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, (string) $membership->id, self::ACTION_MEMBERSHIP, null, ['user_id' => $user->id, 'key' => $definition['key']], $operator, $reason);
        }
        foreach ($definition['flags'] as $flag) {
            $column = self::FLAGS[$flag];
            if (! $membership->getAttribute($column)) {
                $membership->forceFill([$column => true])->save();
                $this->audit($company, AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, (string) $membership->id, self::ACTION_FLAG, [$column => false], [$column => true, 'key' => $definition['key']], $operator, $reason);
            }
        }
        foreach ($definition['grants'] as $grant) {
            if ($this->grantExists($grant, $company->id, $user->id)) {
                continue;
            }
            [$table, $extra] = $this->grantTarget($grant);
            DB::table($table)->insert(['company_id' => $company->id, 'user_id' => $user->id, 'authorized_at' => now()] + $extra);
            $this->audit($company, 'uat_grant', (string) $user->id, self::ACTION_GRANT, null, ['grant' => $grant, 'table' => $table, 'key' => $definition['key']], $operator, $reason);
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function grantTarget(string $grant): array
    {
        if (isset(self::GRANT_TABLES[$grant])) {
            return [self::GRANT_TABLES[$grant], []];
        }
        if (preg_match('/^leave_approver:([12])$/', $grant, $match)) {
            return ['leave_approvers', ['approval_level' => (int) $match[1]]];
        }
        if (str_starts_with($grant, 'attendance:') && in_array(substr($grant, 11), AttendancePayrollActionGrant::ACTIONS, true)) {
            return ['attendance_payroll_action_grants', ['action_key' => substr($grant, 11)]];
        }

        throw new RuntimeException('Unknown UAT grant '.$grant.'.');
    }

    private function grantExists(string $grant, string $companyId, string $userId): bool
    {
        [$table, $extra] = $this->grantTarget($grant);

        return DB::table($table)->where('company_id', $companyId)->where('user_id', $userId)->where($extra)->exists();
    }

    private function uatCompany(string $code): ?Company
    {
        $company = Company::query()->where('company_code', $code)->first();
        if ($company instanceof Company && $company->getAttribute('source_system') !== self::SOURCE_SYSTEM) {
            throw new RuntimeException('Company code '.$code.' belongs to a company that is not a UAT company. Nothing was changed.');
        }
        if ($company instanceof Company && $company->status !== 'Active') {
            throw new RuntimeException('UAT company '.$code.' is not active. Nothing was changed.');
        }

        return $company;
    }

    /**
     * An existing user is reused only when every membership it holds is in a
     * UAT company; any other user with that email is a real user.
     */
    private function uatUser(string $email): ?User
    {
        $user = User::query()->whereRaw('lower(email) = lower(?)', [$email])->first();
        if (! $user instanceof User) {
            return null;
        }
        $memberships = CompanyMembership::query()->where('user_id', $user->id)->pluck('company_id');
        $uatMemberships = Company::query()->whereIn('id', $memberships)->where('source_system', self::SOURCE_SYSTEM)->count();
        if ($memberships->isEmpty() || $uatMemberships !== $memberships->count()) {
            throw new RuntimeException('The email '.$email.' belongs to an existing user outside the UAT companies. Nothing was changed.');
        }

        return $user;
    }

    /**
     * @param  array<string, string>  $passwords
     */
    private function writeCredentials(string $directory, array $passwords): string
    {
        $directory = rtrim($directory, '\\/');
        $parent = realpath(dirname($directory));
        $repository = (string) realpath(base_path());
        if ($directory === '' || $parent === false) {
            throw new RuntimeException('The credentials directory needs an existing parent directory.');
        }
        $intended = $parent.DIRECTORY_SEPARATOR.basename($directory);
        if (str_starts_with(strtolower($intended.DIRECTORY_SEPARATOR), strtolower($repository.DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Credentials must be stored outside the repository.');
        }
        if (! is_dir($intended) && ! mkdir($intended, 0700, true) && ! is_dir($intended)) {
            throw new RuntimeException('The credentials directory could not be created.');
        }
        $resolved = (string) realpath($intended);
        $file = $resolved.DIRECTORY_SEPARATOR.'uat_phase1_credentials_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(6)).'.txt';
        $lines = ['# Phase 1 UAT credentials. Share privately; do not commit or paste into reports.'];
        foreach ($passwords as $email => $password) {
            $lines[] = $email."\t".$password;
        }
        if (file_put_contents($file, implode(PHP_EOL, $lines).PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('The credentials file could not be written.');
        }
        @chmod($file, 0600);
        if (PHP_OS_FAMILY === 'Windows') {
            $owner = (string) getenv('USERNAME');
            $restricted = $owner !== '' && Process::run(['icacls', $file, '/inheritance:r', '/grant:r', $owner.':F'])->successful();
            if (! $restricted) {
                unlink($file);
                throw new RuntimeException('Access to the credentials file could not be restricted. Nothing was written.');
            }
        }

        return $file;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function operatorAndReason(string $operator, string $reason): array
    {
        $operator = trim($operator);
        $reason = trim($reason);
        if ($operator === '' || $reason === '') {
            throw new RuntimeException('Applying UAT provisioning needs --operator and --reason.');
        }

        return [$operator, $reason];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(Company $company, string $subjectKind, string $subjectId, string $action, ?array $previous, array $new, string $operator, string $reason): void
    {
        AuditEvent::query()->create([
            'company_id' => $company->id,
            'subject_kind' => $subjectKind,
            'subject_id' => $subjectId,
            'action_kind' => $action,
            'acting_user_id' => null,
            'acted_at' => now(),
            'previous_value' => $previous,
            'new_value' => $new + ['operator' => $operator, 'company_code' => $company->getAttribute('company_code'), 'source_system' => self::SOURCE_SYSTEM],
            'reason' => 'UAT provisioning by '.$operator.': '.$reason,
        ]);
    }
}
