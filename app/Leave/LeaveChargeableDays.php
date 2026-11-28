<?php

namespace App\Leave;

use App\Attendance\ScheduleResolver;
use App\Models\AttendancePolicy;
use App\Models\RosterSourceDay;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Classifies each requested date with the attendance schedule precedence:
 * published roster entry, then the company calendar (working-day exception,
 * holiday, weekly off), then the shift assignment. The legacy roster-window
 * mode uses the stored day code, as attendance does. A date that cannot be
 * resolved refuses the request; no default schedule is assumed.
 */
class LeaveChargeableDays
{
    public function __construct(private ScheduleResolver $resolver) {}

    /**
     * @return list<array{leave_date: string, day_kind: string}>
     */
    public function classify(string $companyId, string $employeeId, Carbon $from, Carbon $to): array
    {
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();
        if (! $policy instanceof AttendancePolicy) {
            throw ValidationException::withMessages([
                'start_date' => 'Attendance setup is incomplete for this company, so working days cannot be determined.',
            ]);
        }
        $days = [];
        for ($date = $from->copy(); $date->lessThanOrEqualTo($to); $date->addDay()) {
            $days[] = ['leave_date' => $date->toDateString(), 'day_kind' => $this->dayKind($companyId, $employeeId, $date->copy(), $policy)];
        }

        return $days;
    }

    private function dayKind(string $companyId, string $employeeId, Carbon $date, AttendancePolicy $policy): string
    {
        if ($policy->punch_selection === 'margin_first_and_last') {
            $code = RosterSourceDay::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->whereDate('work_date', $date->toDateString())
                ->value('source_day_code');
            if ($code !== null && $code === $policy->non_working_day_code) {
                return 'roster_off';
            }
            if ($code !== null && $code === $policy->working_day_code) {
                return 'working';
            }

            throw ValidationException::withMessages([
                'start_date' => 'No roster day defines whether '.$date->toDateString().' is a working day.',
            ]);
        }

        try {
            return $this->resolver->resolve($companyId, $employeeId, $date, $policy)['day_kind'];
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'start_date' => 'No working-day schedule is available for '.$date->toDateString().': '.collect($exception->errors())->flatten()->first(),
            ]);
        }
    }
}
