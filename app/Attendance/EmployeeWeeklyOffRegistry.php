<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOffAssignment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GAP-P1-WO-01 (D-P1-B): effective-dated employee weekly-off assignments,
 * individual or bulk. A bulk request is all-or-nothing: every employee is
 * checked (company, overlap, finalized period) before anything is written,
 * and one impact report covers all of them. Results are never recalculated
 * automatically. Every assignment and end is audited.
 */
class EmployeeWeeklyOffRegistry
{
    public const SUBJECT = 'employee_weekly_off_assignment';

    public const ACTION_ASSIGNED = 'employee_weekly_off_assigned';

    public const ACTION_ENDED = 'employee_weekly_off_ended';

    public function __construct(private ScheduleChangeGuard $guard) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function history(string $companyId, ?string $employeeId): array
    {
        $codes = Employee::query()->where('company_id', $companyId)->pluck('employee_code', 'id');

        return EmployeeWeeklyOffAssignment::query()
            ->where('company_id', $companyId)
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->orderBy('employee_id')
            ->orderBy('effective_from')
            ->get()
            ->map(fn (EmployeeWeeklyOffAssignment $row): array => $this->row($row, $codes[$row->employee_id] ?? null))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $employeeIds
     * @param  list<int>  $weekdays  empty = explicit no weekly off
     * @return array{assignments: list<array<string, mixed>>, impact: list<array<string, mixed>>}
     */
    public function assign(string $companyId, array $employeeIds, array $weekdays, string $effectiveFrom, ?string $effectiveTo, string $reason, bool $confirmImpact): array
    {
        $employeeIds = array_values(array_unique($employeeIds));
        $from = Carbon::createFromFormat('!Y-m-d', $effectiveFrom);
        $to = $effectiveTo === null ? null : Carbon::createFromFormat('!Y-m-d', $effectiveTo);
        if ($to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The assignment must end on or after its first day.']);
        }
        $reason = trim($reason);
        $mask = 0;
        foreach (array_unique($weekdays) as $weekday) {
            $mask |= 1 << (int) $weekday;
        }

        return $this->transaction(function () use ($companyId, $employeeIds, $mask, $from, $to, $reason, $confirmImpact): array {
            $this->lockCompany($companyId);
            $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->lockForUpdate()->get()->keyBy('id');
            $foreign = array_values(array_diff($employeeIds, $employees->keys()->all()));
            if ($foreign !== []) {
                throw ValidationException::withMessages(['employee_ids' => count($foreign).' selected employee(s) do not belong to the active company. Nothing was assigned.']);
            }
            $conflicts = EmployeeWeeklyOffAssignment::query()
                ->where('company_id', $companyId)
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('effective_from', '<=', ($to ?? Carbon::create(9999, 12, 31))->toDateString())
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
                ->orderBy('employee_id')
                ->get();
            if ($conflicts->isNotEmpty()) {
                $first = $conflicts->first();
                throw ValidationException::withMessages([
                    'effective_from' => $conflicts->count().' selected employee(s) already have a weekly-off assignment in these dates (for example '
                        .($employees[$first->employee_id]->employee_code ?? $first->employee_id).' from '.$first->effective_from->toDateString().' to '.($first->effective_to?->toDateString() ?? 'open')
                        .'). End it first. Nothing was assigned.',
                ]);
            }
            $this->guard->assertNotFinalized($companyId, $from, $to);
            $impact = $this->guard->impact($companyId, $employeeIds, $from, $to);
            $this->guard->assertConfirmed($impact, $confirmImpact);

            $rows = [];
            foreach ($employeeIds as $employeeId) {
                $row = EmployeeWeeklyOffAssignment::query()->create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'weekdays' => $mask,
                    'effective_from' => $from->toDateString(),
                    'effective_to' => $to?->toDateString(),
                    'reason' => $reason,
                    'created_by_user_id' => $this->actorId(),
                ]);
                $values = $this->row($row, $employees[$employeeId]->employee_code);
                app(EmployeeAuditTrail::class)->record($companyId, self::SUBJECT, $row->id, self::ACTION_ASSIGNED, null, $values + ['bulk_size' => count($employeeIds)], $reason);
                $rows[] = $values;
            }

            return ['assignments' => $rows, 'impact' => $impact];
        });
    }

    /**
     * Ends an assignment earlier (never extends it); the company rules apply again after it.
     *
     * @return array{assignment: array<string, mixed>, impact: list<array<string, mixed>>}
     */
    public function end(string $companyId, string $assignmentId, string $effectiveTo, string $reason, bool $confirmImpact): array
    {
        $newTo = Carbon::createFromFormat('!Y-m-d', $effectiveTo);
        $reason = trim($reason);

        return $this->transaction(function () use ($companyId, $assignmentId, $newTo, $reason, $confirmImpact): array {
            $this->lockCompany($companyId);
            $row = EmployeeWeeklyOffAssignment::query()->where('company_id', $companyId)->where('id', $assignmentId)->lockForUpdate()->first();
            if (! $row instanceof EmployeeWeeklyOffAssignment) {
                throw ValidationException::withMessages(['assignment' => 'This weekly-off assignment does not belong to the active company.']);
            }
            if ($newTo->lessThan($row->effective_from)) {
                throw ValidationException::withMessages(['effective_to' => 'The assignment must end on or after its first day.']);
            }
            if ($row->effective_to !== null && ! $newTo->lessThan($row->effective_to)) {
                throw ValidationException::withMessages(['effective_to' => 'An assignment can only be ended earlier. Add a new assignment to extend it.']);
            }
            $affectedFrom = $newTo->copy()->addDay();
            $this->guard->assertNotFinalized($companyId, $affectedFrom, $row->effective_to?->copy(), 'effective_to');
            $impact = $this->guard->impact($companyId, [$row->employee_id], $affectedFrom, $row->effective_to?->copy());
            $this->guard->assertConfirmed($impact, $confirmImpact);
            $previous = $row->effective_to?->toDateString();
            $row->effective_to = $newTo->toDateString();
            $row->save();
            app(EmployeeAuditTrail::class)->record($companyId, self::SUBJECT, $row->id, self::ACTION_ENDED, ['effective_to' => $previous], ['effective_to' => $newTo->toDateString()], $reason);
            $code = Employee::query()->where('company_id', $companyId)->where('id', $row->employee_id)->value('employee_code');

            return ['assignment' => $this->row($row->fresh(), $code), 'impact' => $impact];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(EmployeeWeeklyOffAssignment $row, ?string $employeeCode): array
    {
        return [
            'id' => $row->id,
            'employee_id' => $row->employee_id,
            'employee_code' => $employeeCode,
            'weekdays' => $row->weekdayList(),
            'no_weekly_off' => $row->weekdays === 0,
            'effective_from' => $row->effective_from->toDateString(),
            'effective_to' => $row->effective_to?->toDateString(),
            'reason' => $row->reason,
        ];
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw new \RuntimeException('A weekly-off assignment requires the acting user.');
        }

        return $actorId;
    }

    private function lockCompany(string $companyId): void
    {
        if (! Company::query()->whereKey($companyId)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['company_id' => 'The active company does not exist.']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function transaction(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback) {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                return $callback();
            });
        } catch (QueryException $exception) {
            $state = $exception->errorInfo[0] ?? null;
            if (in_array($state, ['23505', '23P01', '40001', '40P01'], true)) {
                throw ValidationException::withMessages([
                    'effective_from' => $state === '23P01'
                        ? 'Weekly-off assignments of the same employee cannot overlap.'
                        : 'Weekly-off assignments changed at the same time. Reload and try again.',
                ]);
            }

            throw $exception;
        }
    }
}
