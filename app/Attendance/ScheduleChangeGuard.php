<?php

namespace App\Attendance;

use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePeriod;
use App\Models\RosterMonth;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Protects attendance history from schedule changes. Dates in a finalized
 * attendance period or a locked roster month are refused. Dates that already
 * have a calculated result are returned as an impact report; the change is
 * refused until the caller confirms it, and nothing is recalculated here.
 */
class ScheduleChangeGuard
{
    public function assertNotFinalized(string $companyId, Carbon $from, ?Carbon $to, string $field = 'effective_from'): void
    {
        // Callers run this inside their write transaction, after their own row locks.
        // The shared period lock is held to commit, so finalize() cannot close these
        // dates between this check and the schedule write.
        AttendanceLocks::periodsShared($companyId);
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_end', '>=', $from->toDateString())
            ->when($to !== null, fn ($query) => $query->whereDate('period_start', '<=', $to->toDateString()))
            ->exists();
        if ($finalized) {
            throw ValidationException::withMessages([
                $field => 'These dates fall inside a finalized attendance period. Reopen the period before changing schedules.',
            ]);
        }
    }

    /**
     * @param  list<string>  $workDates
     */
    public function assertMonthsOpen(string $companyId, array $workDates, string $field = 'work_date'): void
    {
        $months = collect($workDates)->map(fn (string $date): string => substr($date, 0, 7).'-01')->unique()->values();
        $locked = RosterMonth::query()
            ->where('company_id', $companyId)
            ->where('lock_state', 'locked')
            ->whereIn('roster_month', $months->all())
            ->pluck('roster_month')
            ->map(fn ($month): string => Carbon::parse($month)->format('Y-m'));
        if ($locked->isNotEmpty()) {
            throw ValidationException::withMessages([
                $field => 'The roster for '.$locked->implode(', ').' is locked. Reopen the month with a reason before changing it.',
            ]);
        }
    }

    /**
     * Employee-days that already have a calculated result in the range.
     *
     * @param  list<string>  $employeeIds
     * @param  list<string>|null  $workDates
     * @return list<array{employee_id: string, work_date: string, generation_kind: ?string}>
     */
    public function impact(string $companyId, array $employeeIds, Carbon $from, ?Carbon $to, ?array $workDates = null): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $results = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', '>=', $from->toDateString())
            ->when($to !== null, fn ($query) => $query->whereDate('work_date', '<=', $to->toDateString()))
            ->when($workDates !== null, fn ($query) => $query->whereIn('work_date', $workDates))
            ->orderBy('work_date')
            ->orderBy('employee_id')
            ->get();
        $kinds = AttendanceDayResultVersion::query()
            ->whereIn('id', $results->pluck('current_version_id'))
            ->pluck('generation_kind', 'id');

        return $results->map(fn (AttendanceDayResult $result): array => [
            'employee_id' => $result->employee_id,
            'work_date' => $result->work_date->toDateString(),
            'generation_kind' => $kinds[$result->current_version_id] ?? null,
        ])->values()->all();
    }

    /**
     * @param  list<array{employee_id: string, work_date: string, generation_kind: ?string}>  $impact
     */
    public function assertConfirmed(array $impact, bool $confirmed): void
    {
        if ($impact === [] || $confirmed) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => count($impact).' calculated employee-day(s) would be affected. Review the impact report and confirm. Results are not recalculated automatically.',
            'requires_confirmation' => true,
            'impact' => $impact,
        ], 409));
    }
}
