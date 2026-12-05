<?php

namespace App\Employees;

use App\Attendance\AttendanceEvaluationCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ATT-FIX-01B (H8): on which dates an employee was employed by a company.
 *
 * An employee is eligible on a date covered by one of their employment episodes in
 * that company: from the joining date to the last working date, both included, or
 * open-ended when no last working date is recorded. The episode status does not
 * matter, so an episode that is now inactive or separated still covers the dates
 * it was worked; dates before joining, after separation and between a separation
 * and a rehire are not covered. Only the company's own episodes count.
 *
 * An employee with no recorded episode in the company has no employment facts at
 * all: eligibility is undetermined (null). ATT-FIX-01B2: attendance refuses undetermined
 * employees and the period report lists them as a closing and handoff blocker; the
 * employee master record itself may still be created without an episode.
 */
final class EmploymentEligibility
{
    public const UNDETERMINED = 'The employee has no recorded employment period in this company, so attendance cannot be calculated. Record the joining date (employment episode) first.';

    public const NOT_EMPLOYED = 'The employee is not employed on this date. Attendance applies only from a joining date to a last working date, both included.';

    /**
     * Employment ranges per employee, ['Y-m-d', 'Y-m-d'|null], sorted by joining date.
     * Employees without any episode in the company are absent from the result.
     *
     * @param  list<string>|null  $employeeIds  null for every employee of the company
     * @return array<string, list<array{0: string, 1: ?string}>>
     */
    public function ranges(string $companyId, ?array $employeeIds = null): array
    {
        $query = DB::table('employment_episodes as ep')
            ->join('employees as e', fn ($join) => $join->on('e.id', '=', 'ep.employee_id')->on('e.company_id', '=', 'ep.company_id'))
            ->where('ep.company_id', $companyId)
            ->orderBy('ep.employee_id')
            ->orderBy('ep.joining_date')
            ->select(['ep.employee_id', 'ep.joining_date', 'ep.last_working_date']);
        if ($employeeIds !== null) {
            if ($employeeIds === []) {
                return [];
            }
            $query->whereIn('ep.employee_id', $employeeIds);
        }
        $ranges = [];
        foreach ($query->get() as $row) {
            $ranges[(string) $row->employee_id][] = [
                substr((string) $row->joining_date, 0, 10),
                $row->last_working_date === null ? null : substr((string) $row->last_working_date, 0, 10),
            ];
        }

        return $ranges;
    }

    /**
     * True when employed on the date, false when not, null when the employee has no
     * recorded employment episode in the company (undetermined).
     */
    public function eligibleOn(string $companyId, string $employeeId, string $date): ?bool
    {
        $load = fn (): ?array => $this->ranges($companyId, [$employeeId])[$employeeId] ?? null;
        $cache = AttendanceEvaluationCache::active();
        $ranges = $cache === null ? $load() : $cache->remember('employment|'.$companyId.'|'.$employeeId, $load);

        return $ranges === null ? null : self::covers($ranges, $date);
    }

    /**
     * @param  list<array{0: string, 1: ?string}>  $ranges
     */
    public static function covers(array $ranges, string $date): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from <= $date && ($to === null || $date <= $to)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ATT-FIX-03: the requested (employee, date) pairs that fall outside employment, in input
     * order: 'not_employed' outside every episode, 'no_employment_record' with no episode at all.
     *
     * @param  array<string, list<string>>  $datesByEmployee  employee id => Y-m-d dates
     * @return list<array{employee_id: string, work_date: string, reason: string}>
     */
    public function outside(string $companyId, array $datesByEmployee): array
    {
        $ranges = $this->ranges($companyId, array_map('strval', array_keys($datesByEmployee)));
        $outside = [];
        foreach ($datesByEmployee as $employeeId => $dates) {
            foreach (array_values(array_unique($dates)) as $date) {
                if (! isset($ranges[$employeeId])) {
                    $outside[] = ['employee_id' => (string) $employeeId, 'work_date' => $date, 'reason' => 'no_employment_record'];
                } elseif (! self::covers($ranges[$employeeId], $date)) {
                    $outside[] = ['employee_id' => (string) $employeeId, 'work_date' => $date, 'reason' => 'not_employed'];
                }
            }
        }

        return $outside;
    }

    /**
     * ATT-FIX-03: an actionable message naming each affected employee code and date (up to five).
     *
     * @param  list<array{employee_id: string, work_date: string, reason: string}>  $outside
     * @param  array<string, string>  $codes  employee id => employee code
     */
    public static function message(string $subject, array $outside, array $codes): string
    {
        $examples = array_map(
            fn (array $row): string => ($codes[$row['employee_id']] ?? $row['employee_id']).' '.$row['work_date'].' ('.($row['reason'] === 'no_employment_record' ? 'no recorded employment period' : 'outside employment').')',
            array_slice($outside, 0, 5),
        );

        return $subject.' '.implode('; ', $examples).(count($outside) > 5 ? '; and '.(count($outside) - 5).' more' : '').'. Attendance, leave and roster apply only from a joining date to a last working date, both included.';
    }

    /**
     * @return list<string> every date from $from to $to, both included
     */
    public static function datesBetween(Carbon $from, Carbon $to): array
    {
        $dates = [];
        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * Number of covered dates between $first and $last, both included.
     *
     * @param  list<array{0: string, 1: ?string}>  $ranges
     */
    public static function coveredDays(array $ranges, Carbon $first, Carbon $last): int
    {
        $count = 0;
        for ($day = $first->copy()->startOfDay(); $day->lessThanOrEqualTo($last); $day->addDay()) {
            if (self::covers($ranges, $day->toDateString())) {
                $count++;
            }
        }

        return $count;
    }
}
