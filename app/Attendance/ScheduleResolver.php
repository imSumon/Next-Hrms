<?php

namespace App\Attendance;

use App\Models\AttendancePolicy;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Resolves the schedule for one employee-day from the company shift rule.
 *
 * - default: the dated assignment covering the date, else the undated default.
 * - roster: a published (or legacy-imported) roster entry is required.
 * - hybrid: the roster entry first, then the assignment.
 *
 * A draft roster entry never takes part. A day-off entry resolves to a
 * non-working day; its reference version is the employee's assigned shift so
 * the stored result keeps a shift reference.
 */
class ScheduleResolver
{
    /**
     * Precedence: a published roster entry (shift or day off), then the company
     * calendar (a working-day exception overrides holidays and weekly offs),
     * then the assignment. A calendar non-working day is accepted in strict
     * roster mode. The calendar is skipped for the legacy roster-window mode.
     *
     * overridden_calendar_day_kind (D-P1-B) is set only when a published roster
     * entry wins on a calendar holiday or weekly off.
     *
     * @return array{version: ShiftVersion, off: bool, day_kind: string, source: string, candidate: ShiftAssignmentCandidate, overridden_calendar_day_kind?: ?string}
     */
    public function resolve(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy, bool $useCalendar = true): array
    {
        $cache = AttendanceEvaluationCache::active();
        if ($cache === null) {
            return $this->resolveUncached($companyId, $employeeId, $date, $policy, $useCalendar);
        }

        // The same employee-date is resolved for itself and as both neighbours' neighbour.
        return $cache->remember(
            'resolve|'.$companyId.'|'.$employeeId.'|'.$date->toDateString().'|'.($useCalendar ? '1' : '0').'|'.$policy->shift_winner,
            fn (): array => $this->resolveUncached($companyId, $employeeId, $date, $policy, $useCalendar),
        );
    }

    /**
     * @return array{version: ShiftVersion, off: bool, day_kind: string, source: string, candidate: ShiftAssignmentCandidate}
     */
    private function resolveUncached(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy, bool $useCalendar): array
    {
        $roster = in_array($policy->shift_winner, ['roster', 'hybrid'], true) ? $this->rosterEntry($companyId, $employeeId, $date) : null;
        if ($roster !== null) {
            // D-P1-B: the roster decides the work schedule, but a holiday or weekly
            // off it overrides stays recorded, so its entitlement is never silently lost.
            $calendarKind = $useCalendar ? app(CompanyCalendarRegistry::class)->classifyForEmployee($companyId, $employeeId, $date)['day_kind'] : 'working';
            $overridden = in_array($calendarKind, ['holiday', 'weekly_off'], true) ? $calendarKind : null;
            // D-P1-B (PO 2026-12-05): on a company holiday the published roster still sets the
            // schedule and punch window, but the day stays classified as a holiday, so worked
            // holidays use the holiday-worked code and count as holiday work in payroll, and an
            // unattended rostered holiday is not an absence. Weekly offs stay roster-governed.
            if ($calendarKind === 'holiday') {
                $version = $roster->roster_entry_kind === 'off'
                    ? $this->referenceVersion($companyId, $employeeId, $date, 'This roster day off has no assigned shift to reference. Assign a shift for this date.')
                    : $this->version($companyId, (string) $roster->shift_id, $date);

                return ['version' => $version, 'off' => true, 'day_kind' => 'holiday', 'source' => 'roster', 'candidate' => $roster, 'overridden_calendar_day_kind' => 'holiday'];
            }
            if ($roster->roster_entry_kind === 'off') {
                return ['version' => $this->referenceVersion($companyId, $employeeId, $date, 'This roster day off has no assigned shift to reference. Assign a shift for this date.'), 'off' => true, 'day_kind' => 'roster_off', 'source' => 'roster', 'candidate' => $roster, 'overridden_calendar_day_kind' => $overridden];
            }

            return ['version' => $this->version($companyId, (string) $roster->shift_id, $date), 'off' => false, 'day_kind' => 'working', 'source' => 'roster', 'candidate' => $roster, 'overridden_calendar_day_kind' => $overridden];
        }

        // GAP-P1-WO-01: calendar day, then the employee weekly-off assignment, then the company rules.
        $calendar = $useCalendar ? app(CompanyCalendarRegistry::class)->classifyForEmployee($companyId, $employeeId, $date) : ['day_kind' => 'working'];
        if ($calendar['day_kind'] !== 'working') {
            $assignment = $this->assignment($companyId, $employeeId, $date);
            if ($assignment === null) {
                throw ValidationException::withMessages([
                    'shift_winner' => 'This company '.str_replace('_', ' ', $calendar['day_kind']).' has no assigned shift to reference for this employee. Assign a shift for this date.',
                ]);
            }

            return ['version' => $this->version($companyId, (string) $assignment->shift_id, $date), 'off' => true, 'day_kind' => $calendar['day_kind'], 'source' => 'calendar', 'candidate' => $assignment];
        }

        if ($policy->shift_winner === 'roster') {
            throw ValidationException::withMessages([
                'shift_winner' => 'No published roster entry exists for this employee and date.',
            ]);
        }
        $assignment = $this->assignment($companyId, $employeeId, $date);
        if ($assignment === null) {
            throw ValidationException::withMessages([
                'shift_winner' => 'The company shift rule has no candidate for this employee and date.',
            ]);
        }

        return ['version' => $this->version($companyId, (string) $assignment->shift_id, $date), 'off' => false, 'day_kind' => 'working', 'source' => 'assignment', 'candidate' => $assignment];
    }

    private function referenceVersion(string $companyId, string $employeeId, Carbon $date, string $message): ShiftVersion
    {
        $assignment = $this->assignment($companyId, $employeeId, $date);
        if ($assignment === null) {
            throw ValidationException::withMessages(['shift_winner' => $message]);
        }

        return $this->version($companyId, (string) $assignment->shift_id, $date);
    }

    public function rosterEntry(string $companyId, string $employeeId, Carbon $date): ?ShiftAssignmentCandidate
    {
        return ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'roster')
            ->whereDate('roster_work_date', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('roster_state')->orWhere('roster_state', 'published'))
            ->first();
    }

    public function assignment(string $companyId, string $employeeId, Carbon $date): ?ShiftAssignmentCandidate
    {
        $dated = ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'default')
            ->whereNotNull('effective_from')
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->orderByDesc('effective_from')
            ->first();

        return $dated ?? ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'default')
            ->whereNull('effective_from')
            ->first();
    }

    public function version(string $companyId, string $shiftId, Carbon $date): ShiftVersion
    {
        $cache = AttendanceEvaluationCache::active();

        return $cache === null
            ? $this->loadVersion($companyId, $shiftId, $date)
            : $cache->remember('version|'.$companyId.'|'.$shiftId.'|'.$date->toDateString(), fn (): ShiftVersion => $this->loadVersion($companyId, $shiftId, $date));
    }

    private function loadVersion(string $companyId, string $shiftId, Carbon $date): ShiftVersion
    {
        $version = ShiftVersion::query()
            ->where('company_id', $companyId)
            ->where('shift_id', $shiftId)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->orderByDesc('effective_from')
            ->first();
        if (! $version instanceof ShiftVersion) {
            throw ValidationException::withMessages([
                'shift_id' => 'The winning shift has no version on this date.',
            ]);
        }

        return $version;
    }
}
