<?php

namespace App\Employees;

use App\Attendance\AttendancePayrollActionGrantCheck;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Step 19B M4-B4C: authenticated HR approval of an initial-department
 * decision artifact, and its verification before an import.
 *
 * Trust boundary: the approver is the authenticated session user, never a
 * value from the artifact. Approving or revoking needs an active membership
 * and the company-scoped approve_initial_employment_facts grant. The approval
 * is an audit event (subject initial_department_approval, id generated here)
 * holding the server-computed SHA-256 of the exact artifact bytes, the
 * company, the cut-over date and an expiry. Applying needs that approval
 * unrevoked, unexpired and matching byte-for-byte, an approver who still holds
 * the grant, and an importing actor who is not the approver.
 */
class InitialDepartmentApprovalRegistry
{
    public const ACTION = AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS;

    public const DEFAULT_DAYS = 7;

    public const MAX_DAYS = 30;

    public const CONFLICT_MESSAGE = 'The current import plan has conflicts; resolve them before approving.';

    public function __construct(
        private InitialDepartmentFactImporter $importer,
        private InitialDepartmentSourceResolver $sources,
        private AttendancePayrollActionGrantCheck $grants,
    ) {}

    /**
     * @return array<string, mixed> the recorded approval
     */
    public function approve(string $companyId, string $artifactText, ?string $expiresAt): array
    {
        $approver = $this->authorizedUser($companyId);
        [, $cutover, $decisions, $plan] = $this->evaluate($companyId, $artifactText);
        if (collect($plan)->contains(fn (array $row): bool => $row['status'] === 'conflict')) {
            throw new RuntimeException(self::CONFLICT_MESSAGE);
        }
        $expiry = $this->expiry($expiresAt);
        $approval = [
            'approval_id' => strtoupper((string) Str::ulid()),
            'company_id' => $companyId,
            'cutover_date' => $cutover,
            'artifact_sha256' => strtoupper(hash('sha256', $artifactText)),
            'approver_user_id' => $approver,
            'authorization_basis' => 'attendance_payroll_action_grants:'.self::ACTION,
            'decisions' => count($decisions),
            'planned_creates' => collect($plan)->where('status', 'create')->count(),
            'approved_at' => now()->utc()->toIso8601String(),
            'expires_at' => $expiry->toIso8601String(),
        ];

        return DB::transaction(function () use ($companyId, $approval): array {
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL, $approval['approval_id'],
                AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED, null, $approval, 'HR approval of initial department decisions.');

            return $approval;
        });
    }

    public function revoke(string $companyId, string $approvalId, string $reason): void
    {
        $revoker = $this->authorizedUser($companyId);
        if (trim($reason) === '') {
            throw new RuntimeException('A revocation reason is required.');
        }
        DB::transaction(function () use ($companyId, $approvalId, $reason, $revoker): void {
            // Company row first: serializes with an import that is verifying this approval.
            Company::query()->whereKey($companyId)->lockForUpdate()->first();
            $this->recorded($companyId, $approvalId);
            if ($this->isRevoked($companyId, $approvalId)) {
                throw new RuntimeException('This approval is already revoked.');
            }
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL, $approvalId,
                AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_REVOKED, null, ['approval_id' => $approvalId, 'revoked_by_user_id' => $revoker], trim($reason));
        });
    }

    /**
     * Verifies the approval and applies the import atomically. The importing
     * actor is the authenticated user and must manage employees, and must not
     * be the approver.
     *
     * @return array{approval: array<string, mixed>, plan: list<array<string, mixed>>, created: list<string>}
     */
    public function applyApproved(string $companyId, string $approvalId, string $artifactText, string $cutover): array
    {
        $importer = Auth::id();
        if (! is_string($importer) || $importer === '') {
            throw new RuntimeException('The import needs an authenticated importing actor.');
        }
        $manages = CompanyMembership::query()->where('user_id', $importer)->where('company_id', $companyId)
            ->where('status', 'active')->where('can_manage_employees', true)->exists();
        if (! $manages) {
            throw new RuntimeException('The importing actor must be an active member allowed to manage employees.');
        }

        return DB::transaction(function () use ($companyId, $approvalId, $artifactText, $cutover, $importer): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->first();
            $approval = $this->verify($companyId, $approvalId, $artifactText, $cutover, $importer);
            [$artifact, $source] = $this->artifact($companyId, $artifactText);
            $decisions = $this->importer->approvalDecisions($artifact, $companyId, $cutover, $source['legacy']);
            $result = $this->importer->apply($companyId, $source['source_system'], $source['legacy'], $source['confirmation_required'], $cutover, $decisions,
                InitialDepartmentFactImporter::REASON.' HR approval '.$approvalId.'.');
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL, $approvalId,
                AuditEvent::ACTION_INITIAL_DEPARTMENT_IMPORT_APPLIED, null, [
                    'approval_id' => $approvalId,
                    'approver_user_id' => $approval['approver_user_id'],
                    'authorization_basis' => $approval['authorization_basis'],
                    'artifact_sha256' => $approval['artifact_sha256'],
                    'cutover_date' => $cutover,
                    'importing_user_id' => $importer,
                    'created_assignment_ids' => $result['created'],
                ], 'Initial department import applied under HR approval.');

            return ['approval' => $approval, 'plan' => $result['plan'], 'created' => $result['created']];
        });
    }

    /**
     * @return array<string, mixed> the recorded approval payload
     */
    public function verify(string $companyId, string $approvalId, string $artifactText, string $cutover, string $importer): array
    {
        $approval = $this->recorded($companyId, $approvalId);
        if ($this->isRevoked($companyId, $approvalId)) {
            throw new RuntimeException('This approval has been revoked.');
        }
        if (($approval['company_id'] ?? null) !== $companyId) {
            throw new RuntimeException('This approval is for another company.');
        }
        if (($approval['cutover_date'] ?? null) !== $cutover) {
            throw new RuntimeException('This approval is for another cut-over date.');
        }
        if (! hash_equals((string) ($approval['artifact_sha256'] ?? ''), strtoupper(hash('sha256', $artifactText)))) {
            throw new RuntimeException('The HR decision file does not match the approved file (SHA-256 differs).');
        }
        if (now()->greaterThanOrEqualTo(Carbon::parse((string) ($approval['expires_at'] ?? '1970-01-01')))) {
            throw new RuntimeException('This approval has expired.');
        }
        $approver = (string) ($approval['approver_user_id'] ?? '');
        if (! $this->grants->allows($approver, $companyId, self::ACTION)) {
            throw new RuntimeException('The approver no longer holds the approval authority for this company.');
        }
        if ($approver === $importer) {
            throw new RuntimeException('The importing actor cannot be the approver.');
        }

        return $approval;
    }

    /**
     * M4-B4H-05B: the company's approvals with a status derived from their audit
     * events. Precedence: invalid (record cannot be trusted), applied, revoked,
     * expired, active. Read only.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $companyId): array
    {
        $this->authorizedUser($companyId);
        $all = AuditEvent::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)
            ->orderBy('acted_at')->orderBy('id')
            ->get();
        $events = $all->groupBy('subject_id');
        $approverIds = $all->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED)->pluck('acting_user_id')->filter()->unique()->values();
        $names = \App\Models\User::query()->whereIn('id', $approverIds)->pluck('name', 'id');
        $now = now();
        $rows = [];
        foreach ($events as $approvalId => $group) {
            $recorded = $group->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED)->values();
            if ($recorded->isEmpty()) {
                continue;
            }
            $record = $recorded[0];
            $value = is_array($record->new_value) ? $record->new_value : [];
            $consistent = $recorded->count() === 1
                && ($value['approval_id'] ?? null) === $approvalId
                && ($value['approver_user_id'] ?? null) === $record->acting_user_id
                && ($value['company_id'] ?? null) === $companyId;
            $revoked = $group->firstWhere('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_REVOKED);
            $applied = $group->firstWhere('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_IMPORT_APPLIED);
            $expiresAt = (string) ($value['expires_at'] ?? '');
            $expired = $expiresAt === '' || $now->greaterThanOrEqualTo(Carbon::parse($expiresAt));
            $status = match (true) {
                ! $consistent => 'invalid',
                $applied !== null => 'applied',
                $revoked !== null => 'revoked',
                $expired => 'expired',
                default => 'active',
            };
            $approver = (string) ($value['approver_user_id'] ?? '');
            $rows[] = [
                'approval_id' => $approvalId,
                'status' => $status,
                'cutover_date' => $value['cutover_date'] ?? null,
                'artifact_sha256' => $value['artifact_sha256'] ?? null,
                'approver_user_id' => $approver !== '' ? $approver : null,
                'approver_name' => $names[$approver] ?? null,
                'approver_still_authorized' => $approver !== '' && $this->grants->allows($approver, $companyId, self::ACTION),
                'decisions' => $value['decisions'] ?? null,
                'planned_creates' => $value['planned_creates'] ?? null,
                'approved_at' => $value['approved_at'] ?? null,
                'expires_at' => $expiresAt !== '' ? $expiresAt : null,
                'revoked_at' => $revoked?->acted_at?->toIso8601String(),
                'revocation_reason' => $revoked?->reason,
                'applied_at' => $applied?->acted_at?->toIso8601String(),
            ];
        }

        return collect($rows)->sortByDesc('approved_at')->values()->all();
    }

    /**
     * M4-B4H-05B: read-only preview of exactly what approve() would evaluate:
     * the same parser, decisions and import plan. It never records anything; it
     * runs inside a transaction that is always rolled back.
     *
     * @return array<string, mixed>
     */
    public function preview(string $companyId, string $artifactText): array
    {
        $this->authorizedUser($companyId);
        DB::beginTransaction();
        try {
            [$source, $cutover, $decisions, $plan] = $this->evaluate($companyId, $artifactText);
            $employees = \App\Models\Employee::query()->where('company_id', $companyId)
                ->whereIn('id', collect($plan)->pluck('employee_id'))->get(['id', 'employee_code', 'display_name'])->keyBy('id');
            $departments = \App\Models\Department::query()->where('company_id', $companyId)
                ->whereIn('id', collect($plan)->pluck('department_id')->filter())->pluck('name', 'id');
        } finally {
            DB::rollBack();
        }
        $rows = collect($plan)->map(function (array $row) use ($decisions, $source, $employees, $departments): array {
            $employee = $employees[$row['employee_id']] ?? null;
            $legacy = (string) ($row['legacy_department_key'] ?? '');

            return [
                'employee_source_key' => $row['employee_source_key'],
                'employee_id' => $row['employee_id'],
                'employee_code' => $employee?->employee_code,
                'display_name' => $employee?->display_name,
                'legacy_department_key' => $row['legacy_department_key'],
                'proposed_department_id' => $row['department_id'],
                'proposed_department_name' => $row['department_id'] !== null ? ($departments[$row['department_id']] ?? null) : null,
                'decision' => $decisions[$row['employee_source_key']]['decision'] ?? null,
                'requires_hr_confirmation' => $legacy !== '' && in_array($legacy, $source['confirmation_required'], true),
                'effective_from' => $row['effective_from'],
                'outcome' => $row['status'],
                'reason' => $row['reason'],
            ];
        })->values();

        return [
            'company_id' => $companyId,
            'cutover_date' => $cutover,
            'artifact_sha256' => strtoupper(hash('sha256', $artifactText)),
            'decisions' => count($decisions),
            'summary' => [
                'create' => $rows->where('outcome', 'create')->count(),
                'match' => $rows->where('outcome', 'match')->count(),
                'excluded' => $rows->where('outcome', 'excluded')->count(),
                'conflict' => $rows->where('outcome', 'conflict')->count(),
                'hr_confirmation_required' => $rows->where('reason', 'hr_confirmation_required')->count(),
                'by_reason' => $rows->whereNotNull('reason')->countBy('reason')->sortKeys()->all(),
            ],
            'approvable' => $rows->where('outcome', 'conflict')->isEmpty(),
            'rows' => $rows->all(),
        ];
    }

    /**
     * The single evaluation used by approve() and preview(): parse the file,
     * resolve the configured source, read the decisions and build the plan.
     *
     * @return array{0: array{source_system: string, legacy: array<string, ?string>, confirmation_required: list<string>}, 1: string, 2: array<string, array{decision: string, department_source_key: string}>, 3: list<array<string, mixed>>}
     */
    private function evaluate(string $companyId, string $artifactText): array
    {
        [$artifact, $source] = $this->artifact($companyId, $artifactText);
        $cutover = (string) $artifact['cutover_date'];
        $decisions = $this->importer->approvalDecisions($artifact, $companyId, $cutover, $source['legacy']);
        $plan = $this->importer->plan($companyId, $source['source_system'], $source['legacy'], $source['confirmation_required'], $cutover, $decisions);

        return [$source, $cutover, $decisions, $plan];
    }

    private function authorizedUser(string $companyId): string
    {
        $userId = Auth::id();
        if (! is_string($userId) || $userId === '' || ! $this->grants->allows($userId, $companyId, self::ACTION)) {
            throw new AuthorizationException('Approving initial employment facts is not authorized for this company.');
        }

        return $userId;
    }

    /**
     * @return array<string, mixed>
     */
    private function recorded(string $companyId, string $approvalId): array
    {
        $events = AuditEvent::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)
            ->where('subject_id', $approvalId)
            ->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_RECORDED)
            ->get();
        if ($events->count() !== 1 || ! is_array($events[0]->new_value)) {
            throw new RuntimeException('Unknown approval for this company.');
        }
        $approval = $events[0]->new_value;
        // The recorded approver must be the authenticated user who wrote the event.
        if (($approval['approver_user_id'] ?? null) !== $events[0]->acting_user_id || ($approval['approval_id'] ?? null) !== $approvalId) {
            throw new RuntimeException('The approval record is inconsistent and cannot be trusted.');
        }

        return $approval;
    }

    private function isRevoked(string $companyId, string $approvalId): bool
    {
        return AuditEvent::query()
            ->where('company_id', $companyId)
            ->where('subject_kind', AuditEvent::SUBJECT_INITIAL_DEPARTMENT_APPROVAL)
            ->where('subject_id', $approvalId)
            ->where('action_kind', AuditEvent::ACTION_INITIAL_DEPARTMENT_APPROVAL_REVOKED)
            ->exists();
    }

    /**
     * @return array{0: array<string, mixed>, 1: array{source_system: string, legacy: array<string, ?string>, confirmation_required: list<string>}}
     */
    private function artifact(string $companyId, string $artifactText): array
    {
        $artifact = json_decode($artifactText, true);
        if (! is_array($artifact)) {
            throw new RuntimeException('The HR decision file is not valid JSON.');
        }
        $cutover = (string) ($artifact['cutover_date'] ?? '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutover) === 1 ? Carbon::createFromFormat('!Y-m-d', $cutover) : false;
        if ($date === false || $date->toDateString() !== $cutover) {
            throw new RuntimeException('The HR decision file needs a real cutover_date (YYYY-MM-DD).');
        }
        $source = $this->sources->forCompany($companyId);
        if ($source === null) {
            throw new RuntimeException('No initial department import is configured for this company.');
        }

        return [$artifact, $source];
    }

    private function expiry(?string $expiresAt): Carbon
    {
        $now = now()->utc();
        if ($expiresAt === null || $expiresAt === '') {
            return $now->copy()->addDays(self::DEFAULT_DAYS);
        }
        $expiry = Carbon::parse($expiresAt)->utc();
        if ($expiry->lessThanOrEqualTo($now) || $expiry->greaterThan($now->copy()->addDays(self::MAX_DAYS))) {
            throw new RuntimeException('The approval expiry must be in the future and at most '.self::MAX_DAYS.' days away.');
        }

        return $expiry;
    }
}
