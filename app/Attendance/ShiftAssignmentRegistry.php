<?php

namespace App\Attendance;

use AppmployeesmploymentEligibility;
use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Employees\EmploymentEligibility;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Effective-dated default shift assignments. Overlapping ranges for one
 * employee are skipped and reported, never overwritten. Employee rows are
 * locked in id order so concurrent assignments for the same employee queue.
 */
class ShiftAssignmentRegistry
{
    public function __construct(private ScheduleChangeGuard $guard) {}

    /**
     * @param  list<string>  $employeeIds
     * @return array{assigned: list<array<string, mixed>>, skipped: list<array{employee_id: string, reason: string}>, impact: list<array<string, mixed>>}
     */
    public function assign(string $companyId, array $employeeIds, string $shiftId, string $effectiveFrom, ?string $effectiveTo, bool $confirmImpact): array
    {
        [$from, $to] = $this->range($effectiveFrom, $effectiveTo);
        $employeeIds = array_values(array_unique($employeeIds));
        sort($employeeIds);

        return DB::transaction(function () use ($companyId, $employeeIds, $shiftId, $from, $to, $confirmImpact): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $shift = Shift::query()->where('company_id', $companyId)->where('id', $shiftId)->first();
            if (! $shift instanceof Shift) {
                throw ValidationException::withMessages(['shift_id' => 'This shift does not belong to the active company.']);
            }
            $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($employees->count() !== count($employeeIds)) {
                throw ValidationException::withMessages(['employee_ids' => 'Every employee must belong to the active company.']);
            }
            $this->guard->assertNotFinalized($companyId, $from, $to);
            // ATT-FIX-03 (H8-F2): a dated assignment must start inside employment and, when it has an end
            // date, stay inside employment to its end (no gap). An open-ended assignment may outlive a
            // later separation: attendance never counts days outside employment (H8). The whole batch is
            // refused, naming each employee and date; nothing is saved.
            $dates = EmploymentEligibility::datesBetween($from, $to ?? $from);
            $outside = app(EmploymentEligibility::class)->outside($companyId, array_fill_keys($employeeIds, $dates));
            if ($outside !== []) {
                $codes = $employees->map(fn (Employee $employee): string => (string) $employee->employee_code)->all();
                $first = [];
                foreach ($outside as $row) {
                    $first[$row['employee_id']] ??= $row;
                }
                throw ValidationException::withMessages(['employee_ids' => EmploymentEligibility::message('These assignments are outside employment:', array_values($first), $codes)]);
            }

            $skipped = [];
            $accepted = [];
            foreach ($employeeIds as $employeeId) {
                $conflict = $this->dated($companyId, $employeeId)->first(fn (ShiftAssignmentCandidate $row): bool => $this->overlaps($row, $from, $to));
                if ($conflict instanceof ShiftAssignmentCandidate) {
                    $skipped[] = [
                        'employee_id' => $employeeId,
                        'reason' => 'Overlaps the assignment from '.$conflict->effective_from->toDateString().' to '.($conflict->effective_to?->toDateString() ?? 'open').'.',
                    ];

                    continue;
                }
                $accepted[] = $employeeId;
            }

            $impact = $this->guard->impact($companyId, $accepted, $from, $to);
            $this->guard->assertConfirmed($impact, $confirmImpact);

            $assigned = [];
            foreach ($accepted as $employeeId) {
                $row = ShiftAssignmentCandidate::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'shift_id' => $shift->id,
                    'candidate_kind' => 'default',
                    'effective_from' => $from->toDateString(),
                    'effective_to' => $to?->toDateString(),
                ]);
                $this->audit($companyId, $row->id, AuditEvent::ACTION_SHIFT_ASSIGNMENT_CREATED, null, $this->row($row));
                $assigned[] = $this->row($row);
            }

            return ['assigned' => $assigned, 'skipped' => $skipped, 'impact' => $impact];
        });
    }

    /**
     * @return array{assignment: array<string, mixed>, impact: list<array<string, mixed>>}
     */
    public function end(string $companyId, string $assignmentId, string $effectiveTo, bool $confirmImpact): array
    {
        $newTo = Carbon::createFromFormat('!Y-m-d', $effectiveTo);

        return DB::transaction(function () use ($companyId, $assignmentId, $newTo, $confirmImpact): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $row = ShiftAssignmentCandidate::query()
                ->where('company_id', $companyId)
                ->where('id', $assignmentId)
                ->where('candidate_kind', 'default')
                ->whereNotNull('effective_from')
                ->first();
            if (! $row instanceof ShiftAssignmentCandidate) {
                throw ValidationException::withMessages(['assignment_id' => 'This dated assignment does not belong to the active company.']);
            }
            Employee::query()->where('company_id', $companyId)->where('id', $row->employee_id)->lockForUpdate()->first();
            $row = $row->fresh();
            if ($newTo->lessThan($row->effective_from)) {
                throw ValidationException::withMessages(['effective_to' => 'The assignment must end on or after its first day.']);
            }
            if ($row->effective_to !== null && ! $newTo->lessThan($row->effective_to)) {
                throw ValidationException::withMessages(['effective_to' => 'An assignment can only be ended earlier. Create a new assignment to extend it.']);
            }
            $affectedFrom = $newTo->copy()->addDay();
            $this->guard->assertNotFinalized($companyId, $affectedFrom, $row->effective_to, 'effective_to');
            $impact = $this->guard->impact($companyId, [$row->employee_id], $affectedFrom, $row->effective_to);
            $this->guard->assertConfirmed($impact, $confirmImpact);

            $previous = $row->effective_to?->toDateString();
            $row->effective_to = $newTo->toDateString();
            $row->save();
            $this->audit($companyId, $row->id, AuditEvent::ACTION_SHIFT_ASSIGNMENT_ENDED, ['effective_to' => $previous], ['effective_to' => $newTo->toDateString()]);

            return ['assignment' => $this->row($row->fresh()), 'impact' => $impact];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $companyId, ?string $employeeId): array
    {
        return ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('candidate_kind', 'default')
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->with(['employee', 'shift'])
            ->orderBy('employee_id')
            ->orderByRaw('effective_from NULLS FIRST')
            ->get()
            ->map(fn (ShiftAssignmentCandidate $row): array => $this->row($row) + [
                'employee_code' => $row->employee?->employee_code,
                'display_name' => $row->employee?->display_name,
                'shift_name' => $row->shift?->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function row(ShiftAssignmentCandidate $row): array
    {
        return [
            'id' => $row->id,
            'employee_id' => $row->employee_id,
            'shift_id' => $row->shift_id,
            'effective_from' => $row->effective_from?->toDateString(),
            'effective_to' => $row->effective_to?->toDateString(),
            'dated' => $row->effective_from !== null,
        ];
    }

    /**
     * @return Collection<int, ShiftAssignmentCandidate>
     */
    private function dated(string $companyId, string $employeeId): Collection
    {
        return ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'default')
            ->whereNotNull('effective_from')
            ->lockForUpdate()
            ->get();
    }

    private function overlaps(ShiftAssignmentCandidate $row, Carbon $from, ?Carbon $to): bool
    {
        $startsBeforeNewEnds = $to === null || ! $row->effective_from->greaterThan($to);
        $endsAfterNewStarts = $row->effective_to === null || ! $row->effective_to->lessThan($from);

        return $startsBeforeNewEnds && $endsAfterNewStarts;
    }

    /**
     * @return array{0: Carbon, 1: ?Carbon}
     */
    private function range(string $effectiveFrom, ?string $effectiveTo): array
    {
        $from = Carbon::createFromFormat('!Y-m-d', $effectiveFrom);
        $to = $effectiveTo === null ? null : Carbon::createFromFormat('!Y-m-d', $effectiveTo);
        if ($to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The assignment must end on or after its first day.']);
        }

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $companyId, string $subjectId, string $action, ?array $previous, ?array $new): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_SHIFT_ASSIGNMENT, $subjectId, $action, $previous, $new);
    }
}
