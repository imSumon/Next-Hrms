<?php

namespace App\Payroll;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmployeeSalaryAssignmentLine;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * PAY-M1b-2B: versioned employee salary assignments (decision document
 * sections 10, 18 and 20).
 *
 * - The caller supplies the company from the authorized company context. Every
 *   lookup is scoped by company and employee, and every version by employment
 *   episode.
 * - Dates are inclusive at this API. The database stores a half-open interval
 *   [effective_from, effective_to).
 * - Amounts are exact decimal strings (numeric(14,2)); floats are refused.
 * - The version and line_count are derived here. Callers send
 *   expected_latest_version and expected_latest_state (both null when no
 *   version exists yet) for optimistic concurrency (D-C03B); both are checked
 *   against the latest version after the locks, before any write.
 * - A revision closes its predecessor and creates the replacement atomically,
 *   together with the audit events. The deferred line check is forced before
 *   success, and any database failure, including at commit, is translated by
 *   SalaryDatabaseErrors without exposing the original (D6).
 * - History is never edited, deleted, unvoided or automatically reactivated.
 *   Reactivation is only the explicit, exact restoration of D-2B-2.
 * - Eligibility (D-2A-1, D-2B-1, D-2B-3): only recurring_salary heads; a new
 *   line needs an active head under an active subcategory. An inactive head (or
 *   one under an inactive subcategory) is allowed only as an unchanged
 *   carry-forward of the immediate predecessor in the same episode: the same
 *   head ID and the exact same amount.
 * - Mutations run with a five-second transaction-local lock timeout
 *   (SalaryLockTimeout, D-2B-6); a timeout becomes 409 and is never retried.
 * - Lock order, shared with SalaryStructureRegistry: employee (FOR NO KEY UPDATE, D-2B-5),
 *   the employee's assignment versions (FOR UPDATE, by version), employment
 *   episodes (FOR SHARE), subcategories (FOR SHARE, by id), then heads
 *   (FOR SHARE, by id). The structure registry never locks a head before a
 *   subcategory, so the two cannot deadlock on each other.
 * - Audit payloads carry IDs, versions, dates and reasons only, never amounts.
 */
class SalaryAssignmentRegistry
{
    private const AMOUNT_PATTERN = '/^\d{1,12}(\.\d{1,2})?$/';

    private const ULID_PATTERN = '/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/';

    private const MAX_LINES = 100;

    public const STATE_CURRENT = 'current';

    public const STATE_CLOSED = 'closed';

    public const STATE_VOIDED = 'voided';

    public const STATES = [self::STATE_CURRENT, self::STATE_CLOSED, self::STATE_VOIDED];

    private const REFUSAL = 'This salary change is not allowed: salary history cannot be edited, reopened, backdated or overlapped.';

    public function __construct(private SalaryDatabaseErrors $errors) {}

    /**
     * Every version for the employee in this company, oldest first, with lines.
     *
     * @return Collection<int, EmployeeSalaryAssignment>
     */
    public function history(string $companyId, string $employeeId): Collection
    {
        return EmployeeSalaryAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->with('lines')
            ->orderBy('version')
            ->get();
    }

    /**
     * The non-voided version in effect on the given inclusive date, if any
     * (section 10.4 item 5: effective_from <= date < effective_to).
     *
     * D-2B-4: this is salary ASSIGNMENT VALIDITY only. It does not establish
     * employment or payroll eligibility: a version stays valid through an
     * employment gap until a later version closes it. Payroll callers must
     * independently check the returned version's employment episode
     * (joining_date and last_working_date) before paying for that date.
     */
    public function activeOn(string $companyId, string $employeeId, string $date): ?EmployeeSalaryAssignment
    {
        $day = $this->date($date, 'date')->toDateString();

        return EmployeeSalaryAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereNull('voided_at')
            ->where('effective_from', '<=', $day)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $day))
            ->with('lines')
            ->first();
    }

    /**
     * Initial assignment, ordinary revision, rehire first version, or ordinary
     * replacement after a void.
     *
     * @param  array<string, mixed>  $input  employment_episode_id, effective_from_inclusive, reason, expected_latest_version, lines
     */
    public function assign(string $companyId, string $employeeId, array $input): EmployeeSalaryAssignment
    {
        $this->allowOnly($input, ['employment_episode_id', 'effective_from_inclusive', 'reason', 'expected_latest_version', 'expected_latest_state', 'lines']);
        $episodeId = $this->identifier($input['employment_episode_id'] ?? null, 'employment_episode_id');
        $from = $this->date($input['effective_from_inclusive'] ?? null, 'effective_from_inclusive');
        $reason = $this->reason($input['reason'] ?? null, 'reason');
        $expected = $this->expectedVersion($input);
        $expectedState = $this->expectedState($input, $expected);
        $lines = $this->lines($input['lines'] ?? null);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $employeeId, $episodeId, $from, $reason, $expected, $expectedState, $lines, $actorId): EmployeeSalaryAssignment {
            $this->lockEmployee($companyId, $employeeId);
            $versions = $this->lockVersions($companyId, $employeeId);
            $this->assertExpectedLatest($versions, $expected, $expectedState);
            $episode = $this->episode($companyId, $employeeId, $episodeId);
            $this->assertWithinEpisode($episode, $from);

            $live = $versions->whereNull('voided_at');
            $open = $live->first(fn (EmployeeSalaryAssignment $version): bool => $version->effective_to === null);
            $predecessor = null;
            $closeOtherEpisode = null;
            $base = [];

            if ($open instanceof EmployeeSalaryAssignment) {
                if ($from->lessThanOrEqualTo($open->effective_from)) {
                    throw ValidationException::withMessages(['effective_from_inclusive' => 'A new version must start after the current version starts. Backdating is not supported.']);
                }
                if ($open->employment_episode_id === $episodeId) {
                    $predecessor = $open;
                    $base = $this->lineMap($open);
                } else {
                    // Rehire: no carry-forward (D-2B-3); close the earlier episode's open version only if that episode ended first.
                    $oldEpisode = $this->episode($companyId, $employeeId, (string) $open->employment_episode_id);
                    $lastWorking = $oldEpisode->last_working_date === null ? null : $this->storedDate($oldEpisode->last_working_date);
                    if ($lastWorking === null || ! $lastWorking->lessThan($from)) {
                        throw ValidationException::withMessages(['employment_episode_id' => 'The current salary belongs to another employment episode that has not ended before this date.']);
                    }
                    $closeOtherEpisode = $open;
                }
            } else {
                $this->assertNoOverlap($live, $from);
            }

            $heads = $this->lockHeads($companyId, array_keys($lines));
            $carried = $this->assertEligible($heads, $lines, $base);
            $this->assertHasEarning($heads);

            $closing = $predecessor ?? $closeOtherEpisode;
            if ($closing instanceof EmployeeSalaryAssignment) {
                $this->close($closing, $from, $actorId);
            }
            $assignment = $this->insert($companyId, $employeeId, $episodeId, $this->nextVersion($versions), $predecessor?->id, $from, $reason, $lines, $actorId);

            $this->audit($companyId, (string) $assignment->id, AuditEvent::ACTION_SALARY_ASSIGNMENT_CREATED, null, [
                'version' => $assignment->version,
                'employment_episode_id' => $episodeId,
                'effective_from_inclusive' => $from->toDateString(),
                'previous_assignment_id' => $predecessor?->id,
                'pay_component_ids' => array_keys($lines),
                'carried_forward_inactive_pay_component_ids' => $carried,
                'line_count' => count($lines),
            ], $reason);
            if ($closing instanceof EmployeeSalaryAssignment) {
                $this->audit($companyId, (string) $closing->id, AuditEvent::ACTION_SALARY_ASSIGNMENT_SUPERSEDED, ['effective_until_inclusive' => null], [
                    'version' => $closing->version,
                    'effective_until_inclusive' => $from->subDay()->toDateString(),
                    'superseded_by_assignment_id' => $assignment->id,
                    'superseded_by_version' => $assignment->version,
                    'employment_episode_changed' => $closing === $closeOtherEpisode,
                ], $reason);
            }

            return $assignment->load('lines');
        });
    }

    /**
     * Voids the latest non-voided version. The predecessor is never reopened.
     *
     * @param  array<string, mixed>  $input  reason, expected_latest_version
     */
    public function void(string $companyId, string $assignmentId, array $input): EmployeeSalaryAssignment
    {
        $this->allowOnly($input, ['reason', 'expected_latest_version', 'expected_latest_state']);
        $assignmentId = $this->identifier($assignmentId, 'assignment_id');
        $reason = $this->reason($input['reason'] ?? null, 'reason');
        $expected = $this->expectedVersion($input);
        $expectedState = $this->expectedState($input, $expected);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $assignmentId, $reason, $expected, $expectedState, $actorId): EmployeeSalaryAssignment {
            $employeeId = EmployeeSalaryAssignment::query()->where('company_id', $companyId)->where('id', $assignmentId)->value('employee_id');
            if (! is_string($employeeId)) {
                throw ValidationException::withMessages(['assignment_id' => 'The salary assignment is not in this company.']);
            }
            $this->lockEmployee($companyId, $employeeId);
            $versions = $this->lockVersions($companyId, $employeeId);
            $this->assertExpectedLatest($versions, $expected, $expectedState);

            $target = $versions->firstWhere('id', $assignmentId);
            if (! $target instanceof EmployeeSalaryAssignment || $target->voided_at !== null) {
                throw ValidationException::withMessages(['assignment_id' => 'This salary assignment is already voided. A void cannot be undone.']);
            }
            $latestLive = $versions->whereNull('voided_at')->last();
            if ($latestLive?->id !== $target->id) {
                throw ValidationException::withMessages(['assignment_id' => 'Only the latest non-voided salary assignment can be voided.']);
            }

            $target->forceFill(['voided_at' => now(), 'voided_by_user_id' => $actorId, 'void_reason' => $reason])->save();
            $this->audit($companyId, (string) $target->id, AuditEvent::ACTION_SALARY_ASSIGNMENT_VOIDED, ['voided' => false], [
                'voided' => true,
                'version' => $target->version,
                'employment_episode_id' => $target->employment_episode_id,
            ], $reason);

            return $target->refresh()->load('lines');
        });
    }

    /**
     * D-2B-2: explicit, exact restoration of the immediately preceding
     * non-voided version after the latest version was voided.
     *
     * @param  array<string, mixed>  $input  restore_from_assignment_id, effective_from_inclusive, reason, expected_latest_version, lines
     */
    public function reactivate(string $companyId, string $employeeId, array $input): EmployeeSalaryAssignment
    {
        $this->allowOnly($input, ['restore_from_assignment_id', 'effective_from_inclusive', 'reason', 'expected_latest_version', 'expected_latest_state', 'lines']);
        $sourceId = $this->identifier($input['restore_from_assignment_id'] ?? null, 'restore_from_assignment_id');
        $from = $this->date($input['effective_from_inclusive'] ?? null, 'effective_from_inclusive');
        $reason = $this->reason($input['reason'] ?? null, 'reason');
        $expected = $this->expectedVersion($input);
        $expectedState = $this->expectedState($input, $expected);
        $lines = $this->lines($input['lines'] ?? null);
        $actorId = $this->actorId();

        return $this->guarded(function () use ($companyId, $employeeId, $sourceId, $from, $reason, $expected, $expectedState, $lines, $actorId): EmployeeSalaryAssignment {
            $this->lockEmployee($companyId, $employeeId);
            $versions = $this->lockVersions($companyId, $employeeId);
            $this->assertExpectedLatest($versions, $expected, $expectedState);

            $latest = $versions->last();
            if (! $latest instanceof EmployeeSalaryAssignment || $latest->voided_at === null) {
                throw ValidationException::withMessages(['restore_from_assignment_id' => 'Reactivation is only available when the latest salary version has been voided.']);
            }
            $source = $versions->whereNull('voided_at')->last();
            if (! $source instanceof EmployeeSalaryAssignment || $source->id !== $sourceId) {
                throw ValidationException::withMessages(['restore_from_assignment_id' => 'Only the immediately preceding non-voided version of this employee can be restored.']);
            }
            if ($source->employment_episode_id !== $latest->employment_episode_id) {
                throw ValidationException::withMessages(['restore_from_assignment_id' => 'The version to restore belongs to a different employment episode.']);
            }
            if ($source->effective_to === null) {
                throw ValidationException::withMessages(['restore_from_assignment_id' => 'The version to restore is still in effect.']);
            }
            if ($from->lessThan($source->effective_to)) {
                throw ValidationException::withMessages(['effective_from_inclusive' => 'The restored version must start on or after the day after the restored version ended.']);
            }
            $episode = $this->episode($companyId, $employeeId, (string) $source->employment_episode_id);
            $this->assertWithinEpisode($episode, $from);
            if ($lines !== $this->lineMap($source)) {
                throw ValidationException::withMessages(['lines' => 'A reactivation must restore exactly the same salary heads and amounts as the version being restored.']);
            }

            $assignment = $this->insert($companyId, $employeeId, (string) $source->employment_episode_id, $this->nextVersion($versions), (string) $source->id, $from, $reason, $lines, $actorId);
            $this->audit($companyId, (string) $assignment->id, AuditEvent::ACTION_SALARY_ASSIGNMENT_REACTIVATED, null, [
                'version' => $assignment->version,
                'employment_episode_id' => $source->employment_episode_id,
                'effective_from_inclusive' => $from->toDateString(),
                'restored_from_assignment_id' => $source->id,
                'restored_from_version' => $source->version,
                'voided_assignment_id' => $latest->id,
                'voided_version' => $latest->version,
                'pay_component_ids' => array_keys($lines),
                'line_count' => count($lines),
            ], $reason);

            return $assignment->load('lines');
        });
    }

    private function lockEmployee(string $companyId, string $employeeId): void
    {
        // D-2B-5: FOR NO KEY UPDATE still conflicts with FOR UPDATE / FOR NO KEY UPDATE / FOR SHARE (salary operations and
        // EmploymentEpisodeRegistry serialize per employee; deletion and key changes stay blocked) but not with the
        // FOR KEY SHARE taken by ordinary foreign-key inserts that reference the employee.
        $employee = Employee::query()->where('company_id', $companyId)->where('id', $employeeId)->lock('for no key update')->first(['id']);
        if (! $employee instanceof Employee) {
            throw ValidationException::withMessages(['employee_id' => 'The employee is not in this company.']);
        }
    }

    /**
     * @return Collection<int, EmployeeSalaryAssignment>
     */
    private function lockVersions(string $companyId, string $employeeId): Collection
    {
        return EmployeeSalaryAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->orderBy('version')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  Collection<int, EmployeeSalaryAssignment>  $versions
     */
    private function assertExpectedLatest(Collection $versions, ?int $expectedVersion, ?string $expectedState): void
    {
        // D-C03B: compare both preconditions with the same authoritative latest row, read after the employee and
        // version locks and before any write. A void does not change the version number, so the state is what
        // tells a stale "current" expectation apart from a deliberate replacement after a void.
        $latest = $versions->sortBy('version')->last();
        $actualVersion = $latest instanceof EmployeeSalaryAssignment ? (int) $latest->version : null;
        $actualState = $latest instanceof EmployeeSalaryAssignment ? self::stateOf($latest) : null;
        if ($actualVersion !== $expectedVersion || $actualState !== $expectedState) {
            throw new ConflictHttpException('The salary assignment changed since it was loaded. Reload and try again.');
        }
    }

    /**
     * The state of one version, as the API reports it: voided, closed (superseded) or current.
     */
    public static function stateOf(EmployeeSalaryAssignment $assignment): string
    {
        return match (true) {
            $assignment->voided_at !== null => self::STATE_VOIDED,
            $assignment->effective_to !== null => self::STATE_CLOSED,
            default => self::STATE_CURRENT,
        };
    }

    /**
     * @param  Collection<int, EmployeeSalaryAssignment>  $versions
     */
    private function nextVersion(Collection $versions): int
    {
        return ((int) ($versions->max('version') ?? 0)) + 1;
    }

    private function episode(string $companyId, string $employeeId, string $episodeId): EmploymentEpisode
    {
        $episode = EmploymentEpisode::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('id', $episodeId)
            ->sharedLock()
            ->first();
        if (! $episode instanceof EmploymentEpisode) {
            throw ValidationException::withMessages(['employment_episode_id' => 'The employment episode does not belong to this employee in this company.']);
        }

        return $episode;
    }

    private function assertWithinEpisode(EmploymentEpisode $episode, CarbonImmutable $from): void
    {
        $joining = $this->storedDate($episode->joining_date);
        $lastWorking = $episode->last_working_date === null ? null : $this->storedDate($episode->last_working_date);
        if ($from->lessThan($joining) || ($lastWorking !== null && $from->greaterThan($lastWorking))) {
            throw ValidationException::withMessages(['effective_from_inclusive' => 'The salary must start within the employment episode.']);
        }
    }

    /**
     * With no open version: the new start must be after every non-voided version's start and end.
     *
     * @param  Collection<int, EmployeeSalaryAssignment>  $live
     */
    private function assertNoOverlap(Collection $live, CarbonImmutable $from): void
    {
        foreach ($live as $version) {
            if ($from->lessThanOrEqualTo($version->effective_from) || ($version->effective_to !== null && $from->lessThan($version->effective_to))) {
                throw ValidationException::withMessages(['effective_from_inclusive' => 'This salary assignment overlaps or precedes an existing version. Backdating is not supported.']);
            }
        }
    }

    /**
     * Reads the heads' (immutable) subcategory IDs, then locks subcategories and heads FOR SHARE in ID order.
     *
     * @param  list<string>  $headIds
     * @return array<string, array{head: PayComponent, subcategory: ?PaySubcategory}>
     */
    private function lockHeads(string $companyId, array $headIds): array
    {
        $subcategoryIds = PayComponent::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $headIds)
            ->whereNotNull('subcategory_id')
            ->distinct()
            ->orderBy('subcategory_id')
            ->pluck('subcategory_id')
            ->all();
        $subcategories = PaySubcategory::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $subcategoryIds)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');
        $heads = PayComponent::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $headIds)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($headIds as $headId) {
            $head = $heads->get($headId);
            if (! $head instanceof PayComponent) {
                throw ValidationException::withMessages(['lines' => 'A salary head is not in this company.']);
            }
            $subcategory = $head->subcategory_id === null ? null : $subcategories->get($head->subcategory_id);
            $result[$headId] = ['head' => $head, 'subcategory' => $subcategory instanceof PaySubcategory ? $subcategory : null];
        }

        return $result;
    }

    /**
     * D-2A-1, D-2B-1, D-2B-3. Returns the IDs of inactive heads carried forward unchanged.
     *
     * @param  array<string, array{head: PayComponent, subcategory: ?PaySubcategory}>  $heads
     * @param  array<string, string>  $lines
     * @param  array<string, string>  $base  the same-episode predecessor's lines; empty when there is none
     * @return list<string>
     */
    private function assertEligible(array $heads, array $lines, array $base): array
    {
        $carried = [];
        foreach ($lines as $headId => $amount) {
            ['head' => $head, 'subcategory' => $subcategory] = $heads[$headId];
            if ($head->payroll_usage !== PayComponent::USAGE_RECURRING_SALARY) {
                throw ValidationException::withMessages(['lines' => 'Only recurring salary heads can be used in a salary assignment. Bonus, overtime, loan recovery and statutory heads are not allowed.']);
            }
            $eligible = (bool) $head->active && $subcategory !== null && (bool) $subcategory->active;
            if ($eligible) {
                continue;
            }
            if (! array_key_exists($headId, $base)) {
                throw ValidationException::withMessages(['lines' => 'Salary head '.$head->code.' is inactive or under an inactive subcategory and cannot be newly used.']);
            }
            if ($base[$headId] !== $amount) {
                throw ValidationException::withMessages(['lines' => 'Salary head '.$head->code.' is inactive or under an inactive subcategory; it can only be carried forward with its amount unchanged.']);
            }
            $carried[] = $headId;
        }

        return $carried;
    }

    /**
     * @param  array<string, array{head: PayComponent, subcategory: ?PaySubcategory}>  $heads
     */
    private function assertHasEarning(array $heads): void
    {
        foreach ($heads as $entry) {
            if ($entry['head']->kind === PayComponent::KIND_EARNING) {
                return;
            }
        }
        throw ValidationException::withMessages(['lines' => 'A salary assignment needs at least one earning line.']);
    }

    private function close(EmployeeSalaryAssignment $version, CarbonImmutable $from, string $actorId): void
    {
        $version->forceFill([
            'effective_to' => $from->toDateString(),
            'closed_at' => now(),
            'closed_by_user_id' => $actorId,
        ])->save();
    }

    /**
     * @param  array<string, string>  $lines
     */
    private function insert(string $companyId, string $employeeId, string $episodeId, int $version, ?string $previousId, CarbonImmutable $from, string $reason, array $lines, string $actorId): EmployeeSalaryAssignment
    {
        $assignment = EmployeeSalaryAssignment::query()->create([
            'company_id' => $companyId,
            'employee_id' => $employeeId,
            'employment_episode_id' => $episodeId,
            'version' => $version,
            'previous_assignment_id' => $previousId,
            'effective_from' => $from->toDateString(),
            'currency' => EmployeeSalaryAssignment::CURRENCY_BDT,
            'source' => EmployeeSalaryAssignment::SOURCE_MANUAL,
            'reason' => $reason,
            'line_count' => count($lines),
            'created_by_user_id' => $actorId,
        ]);
        foreach ($lines as $headId => $amount) {
            EmployeeSalaryAssignmentLine::query()->create([
                'company_id' => $companyId,
                'salary_assignment_id' => $assignment->id,
                'pay_component_id' => $headId,
                'monthly_amount' => $amount,
            ]);
        }

        // Option D: run the deferred line check now so a failure is reported here, not only at commit.
        DB::statement('SET CONSTRAINTS '.EmployeeSalaryAssignment::DEFERRED_LINE_CHECK.' IMMEDIATE');
        DB::statement('SET CONSTRAINTS '.EmployeeSalaryAssignment::DEFERRED_LINE_CHECK.' DEFERRED');

        return $assignment->refresh();
    }

    /**
     * @return array<string, string> head ID => normalized amount, ordered by head ID
     */
    private function lineMap(EmployeeSalaryAssignment $assignment): array
    {
        $map = [];
        foreach ($assignment->lines()->get() as $line) {
            $map[(string) $line->pay_component_id] = (string) BigDecimal::of((string) $line->monthly_amount)->toScale(2);
        }
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * @return array<string, string> head ID => normalized amount, ordered by head ID
     */
    private function lines(mixed $value): array
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            throw ValidationException::withMessages(['lines' => 'At least one salary line is required.']);
        }
        if (count($value) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'A salary assignment can have at most '.self::MAX_LINES.' lines.']);
        }
        $map = [];
        foreach ($value as $index => $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['pay_component_id', 'monthly_amount']) !== []) {
                throw ValidationException::withMessages(["lines.$index" => 'Each line needs only a salary head and a monthly amount.']);
            }
            $headId = $line['pay_component_id'] ?? null;
            if (! is_string($headId) || preg_match(self::ULID_PATTERN, $headId) !== 1) {
                throw ValidationException::withMessages(["lines.$index.pay_component_id" => 'A valid salary head is required.']);
            }
            $amount = $line['monthly_amount'] ?? null;
            if (! is_string($amount) || preg_match(self::AMOUNT_PATTERN, $amount) !== 1) {
                throw ValidationException::withMessages(["lines.$index.monthly_amount" => 'The amount must be a decimal string of zero or more with at most 12 digits and 2 decimal places.']);
            }
            if (array_key_exists($headId, $map)) {
                throw ValidationException::withMessages(["lines.$index.pay_component_id" => 'Each salary head can appear only once.']);
            }
            $map[$headId] = (string) BigDecimal::of($amount)->toScale(2);
        }
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function expectedVersion(array $input): ?int
    {
        if (! array_key_exists('expected_latest_version', $input)) {
            throw ValidationException::withMessages(['expected_latest_version' => 'The latest version you loaded is required (null when there is none).']);
        }
        $value = $input['expected_latest_version'];
        if ($value === null) {
            return null;
        }
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9]\d{0,8}$/', $value) === 1) {
            return (int) $value;
        }
        throw ValidationException::withMessages(['expected_latest_version' => 'The expected latest version must be a positive whole number or null.']);
    }

    /**
     * D-C03B: required with the version; null exactly when the version is null (no salary yet), otherwise one of
     * the reported states. No default is applied.
     *
     * @param  array<string, mixed>  $input
     */
    private function expectedState(array $input, ?int $expectedVersion): ?string
    {
        if (! array_key_exists('expected_latest_state', $input)) {
            throw ValidationException::withMessages(['expected_latest_state' => 'The state of the latest version you loaded is required (null when there is none).']);
        }
        $value = $input['expected_latest_state'];
        if ($value !== null && ! (is_string($value) && in_array($value, self::STATES, true))) {
            throw ValidationException::withMessages(['expected_latest_state' => 'The expected latest state must be current, closed, voided or null.']);
        }
        if (($value === null) !== ($expectedVersion === null)) {
            throw ValidationException::withMessages(['expected_latest_state' => 'The expected latest version and state must both be null (no salary yet) or both be set.']);
        }

        return $value;
    }

    private function date(mixed $value, string $field): CarbonImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
            if ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $value) {
                return $date;
            }
        }
        throw ValidationException::withMessages([$field => 'A valid date (YYYY-MM-DD) is required.']);
    }

    private function storedDate(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse(substr((string) $value, 0, 10))->startOfDay();
    }

    private function reason(mixed $value, string $field): string
    {
        $reason = is_string($value) ? trim($value) : '';
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([$field => 'A reason of up to 500 characters is required.']);
        }

        return $reason;
    }

    private function identifier(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match(self::ULID_PATTERN, $value) !== 1) {
            throw ValidationException::withMessages([$field => 'A valid identifier is required.']);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function allowOnly(array $input, array $allowed): void
    {
        $refused = array_values(array_diff(array_keys($input), $allowed));
        if ($refused !== []) {
            throw ValidationException::withMessages(array_fill_keys($refused, 'This field cannot be supplied.'));
        }
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Salary assignment changes require the acting user.']);
        }

        return $actorId;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, string $subjectId, string $action, ?array $previous, array $new, string $reason): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_SALARY_ASSIGNMENT, $subjectId, $action, $previous, $new, $reason);
    }

    /**
     * Runs the whole transaction, including its commit, and translates database failures safely (D6).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(callable $work): mixed
    {
        try {
            return DB::transaction(fn (): mixed => SalaryLockTimeout::within($work));
        } catch (QueryException|PDOException $error) {
            throw $this->errors->translate($error, self::REFUSAL);
        }
    }
}
