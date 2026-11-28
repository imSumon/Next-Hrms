<?php

namespace App\Employees;

use App\Models\AttendancePeriod;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentEpisode;
use App\Models\RosterMonth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Step 19B M4-B4: plans and applies one initial department fact per eligible
 * employee from a legacy "current department" mapping. It never invents
 * history: each fact starts at max(cut-over date, Open episode joining date)
 * and is open-ended. Writes go through EmploymentAssignmentRegistry::record()
 * (source 'migration'), so its locking, episode, overlap, finalized-period,
 * locked-roster, mirror and audit rules all apply.
 *
 * Statuses: create, match (already recorded), excluded (skipped with a reason),
 * conflict (blocks every write until resolved).
 */
class InitialDepartmentFactImporter
{
    public const REASON = 'Initial department at cut-over (Step 19B M4-B4).';

    public function __construct(private EmploymentAssignmentRegistry $assignments) {}

    /**
     * Validates an HR approval artifact. Returns decisions keyed by employee source key.
     *
     * @param  array<string, mixed>  $artifact
     * @param  array<string, ?string>  $legacyDepartments  employee source key => legacy department key
     * @return array<string, array{decision: string, department_source_key: string}>
     */
    public function approvalDecisions(array $artifact, string $companyId, string $cutover, array $legacyDepartments): array
    {
        // Who approved is never taken from the file: it is the authenticated approver of
        // InitialDepartmentApprovalRegistry. Any approved_by/approved_at text here is ignored.
        foreach (['company_id', 'cutover_date', 'decisions'] as $field) {
            if (! array_key_exists($field, $artifact) || $artifact[$field] === '' || $artifact[$field] === null) {
                throw new RuntimeException('The HR approval artifact is missing '.$field.'.');
            }
        }
        if ($artifact['company_id'] !== $companyId) {
            throw new RuntimeException('The HR approval artifact is for another company.');
        }
        if ($artifact['cutover_date'] !== $cutover) {
            throw new RuntimeException('The HR approval artifact is for another cut-over date.');
        }
        if (! is_array($artifact['decisions'])) {
            throw new RuntimeException('The HR approval artifact decisions must be a list.');
        }
        $decisions = [];
        foreach ($artifact['decisions'] as $entry) {
            $key = is_array($entry) ? (string) ($entry['employee_source_key'] ?? '') : '';
            $decision = is_array($entry) ? ($entry['decision'] ?? null) : null;
            $department = is_array($entry) ? (string) ($entry['department_source_key'] ?? '') : '';
            if ($key === '' || ! array_key_exists($key, $legacyDepartments) || ! in_array($decision, ['include', 'exclude'], true) || $department === '') {
                throw new RuntimeException('The HR approval artifact has an invalid decision entry.');
            }
            if (isset($decisions[$key])) {
                throw new RuntimeException('The HR approval artifact has two decisions for one employee.');
            }
            $decisions[$key] = ['decision' => $decision, 'department_source_key' => $department];
        }

        return $decisions;
    }

    /**
     * @param  array<string, ?string>  $legacyDepartments  employee source key => legacy department key
     * @param  list<string>  $confirmationRequired  legacy department keys that need an explicit include decision
     * @param  array<string, array{decision: string, department_source_key: string}>  $decisions
     * @return list<array<string, mixed>>
     */
    public function plan(string $companyId, string $sourceSystem, array $legacyDepartments, array $confirmationRequired, string $cutover, array $decisions): array
    {
        [$today] = $this->assignments->today($companyId);
        $departments = Department::query()->where('company_id', $companyId)->where('source_system', $sourceSystem)->get()->keyBy('source_key');
        $employees = Employee::query()->where('company_id', $companyId)->where('source_system', $sourceSystem)->orderBy('source_key')->get();
        $episodes = EmploymentEpisode::query()->where('company_id', $companyId)->whereIn('employee_id', $employees->pluck('id'))->get()->groupBy('employee_id');
        $facts = EmploymentAssignment::query()->where('company_id', $companyId)->where('fact_kind', 'department')->whereIn('employee_id', $employees->pluck('id'))->get()->groupBy('employee_id');
        $finalizedEnd = AttendancePeriod::query()->where('company_id', $companyId)->where('period_state', 'finalized')->max('period_end');
        $lockedMonths = RosterMonth::query()->where('company_id', $companyId)->where('lock_state', 'locked')->pluck('roster_month')
            ->map(fn ($month): string => Carbon::parse($month)->format('Y-m'))->all();

        $rows = [];
        foreach ($employees as $employee) {
            $key = (string) $employee->source_key;
            $legacy = array_key_exists($key, $legacyDepartments) ? $legacyDepartments[$key] : null;
            $own = $episodes[$employee->id] ?? collect();
            $open = $own->firstWhere('episode_status', 'Open');
            $department = ($legacy !== null && $legacy !== '' && $legacy !== '0') ? ($departments[$legacy] ?? null) : null;
            $joining = $open instanceof EmploymentEpisode ? Carbon::parse($open->joining_date)->toDateString() : null;
            $from = $joining === null ? null : max($cutover, $joining);
            $row = [
                'employee_source_key' => $key,
                'employee_id' => $employee->id,
                'legacy_department_key' => $legacy,
                'department_id' => $department?->id,
                'joining_date' => $joining,
                'effective_from' => $from,
                'status' => null,
                'reason' => null,
            ];
            $decision = $decisions[$key] ?? null;
            $current = ($facts[$employee->id] ?? collect())->firstWhere('effective_to', null);
            $lastEnd = ($facts[$employee->id] ?? collect())->whereNotNull('effective_to')->max(fn (EmploymentAssignment $f): string => $f->effective_to->toDateString());

            [$row['status'], $row['reason']] = match (true) {
                ! array_key_exists($key, $legacyDepartments) => ['excluded', 'not_in_legacy_source'],
                $own->isEmpty() => ['excluded', 'unresolved_employment_episode'],
                ! $open instanceof EmploymentEpisode => ['excluded', 'closed_employment'],
                $legacy === null || $legacy === '' || $legacy === '0' => ['excluded', 'missing_department'],
                ! $department instanceof Department || $department->status !== 'Active' => ['excluded', 'invalid_or_inactive_department'],
                $decision !== null && $decision['decision'] === 'exclude' => ['excluded', 'excluded_by_hr_decision'],
                $decision !== null && $decision['department_source_key'] !== (string) $legacy => ['excluded', 'hr_decision_department_mismatch'],
                in_array((string) $legacy, $confirmationRequired, true) && ($decision === null || $decision['decision'] !== 'include') => ['excluded', 'hr_confirmation_required'],
                $current instanceof EmploymentAssignment && $current->department_id === $department->id => ['match', 'already_recorded'],
                $current instanceof EmploymentAssignment => ['conflict', 'existing_different_department'],
                $from > $today => ['excluded', 'joins_after_today'],
                $lastEnd !== null && $from < $lastEnd => ['conflict', 'existing_department_history'],
                $employee->department_id !== null && $employee->department_id !== $department->id => ['conflict', 'department_mirror_differs'],
                $finalizedEnd !== null && Carbon::parse($finalizedEnd)->toDateString() >= $from => ['conflict', 'finalized_attendance_period'],
                collect($lockedMonths)->contains(fn (string $month): bool => $month >= substr($from, 0, 7)) => ['conflict', 'locked_roster_month'],
                default => ['create', null],
            };
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Applies the plan atomically. Any conflict, or any refusal from the
     * registry, leaves nothing written.
     *
     * @param  array<string, ?string>  $legacyDepartments
     * @param  list<string>  $confirmationRequired
     * @param  array<string, array{decision: string, department_source_key: string}>  $decisions
     * @return array{plan: list<array<string, mixed>>, created: list<string>}
     */
    public function apply(string $companyId, string $sourceSystem, array $legacyDepartments, array $confirmationRequired, string $cutover, array $decisions, string $reason = self::REASON): array
    {
        return DB::transaction(function () use ($companyId, $sourceSystem, $legacyDepartments, $confirmationRequired, $cutover, $decisions, $reason): array {
            // Serializes importer runs for the company (company row first, as in CompanyCalendarRegistry).
            if (! Company::query()->whereKey($companyId)->lockForUpdate()->exists()) {
                throw new RuntimeException('The company does not exist.');
            }
            $plan = $this->plan($companyId, $sourceSystem, $legacyDepartments, $confirmationRequired, $cutover, $decisions);
            if (collect($plan)->contains(fn (array $row): bool => $row['status'] === 'conflict')) {
                throw new RuntimeException('The plan has conflicts. Nothing was written.');
            }
            $created = [];
            foreach ($plan as $row) {
                if ($row['status'] !== 'create') {
                    continue;
                }
                $result = $this->assignments->record($companyId, $row['employee_id'], $row['effective_from'], $reason, ['department_id' => $row['department_id']], 'migration');
                $created[] = $result['started'][0]->id;
            }
            $after = $this->plan($companyId, $sourceSystem, $legacyDepartments, $confirmationRequired, $cutover, $decisions);
            foreach ($plan as $index => $row) {
                if ($row['status'] === 'create' && $after[$index]['status'] !== 'match') {
                    throw new RuntimeException('Post-import verification failed. Nothing was written.');
                }
            }

            return ['plan' => $plan, 'created' => $created];
        });
    }
}
