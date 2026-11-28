<?php

namespace App\Payroll;

use App\Attendance\AttendancePeriodReport;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollHandoff;
use App\Models\AttendancePayrollHandoffLine;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunAttendanceInput;
use App\Models\PayrollRunDeclaredInput;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll's consumer of a finalized attendance handoff. It copies declared
 * attendance counts per employee; it computes no money.
 */
class PayrollAttendanceIntake
{
    /**
     * @var array<string, string>
     */
    public const ATTENDANCE_INPUTS = [
        'attendance.day_count' => 'Days handed over',
        'attendance.present_days' => 'Present days',
        'attendance.absent_or_incomplete_days' => 'Absent or incomplete days',
        'attendance.non_working_days' => 'Non-working days',
        'attendance.other_status_days' => 'Days with another status',
        'attendance.leave_days' => 'Full-day leave days',
        'attendance.half_leave_days' => 'Half-day leave days',
        'attendance.leave_half_day_units' => 'Leave half-day units (2 per full day, 1 per half day)',
        'attendance.half_leave_incomplete_days' => 'Half-day leave days with an incomplete worked half',
        'attendance.late_seconds' => 'Late seconds',
        'attendance.holiday_worked_days' => 'Holiday days worked',
        'attendance.weekly_off_worked_days' => 'Weekly-off or rostered-off days worked',
        'attendance.late_days' => 'Days late after grace',
        'attendance.early_seconds' => 'Early-departure seconds',
    ];

    /**
     * Subsets of non-working days; they need the day kind of each line's result version.
     *
     * @var list<string>
     */
    public const WORKED_NON_WORKING_INPUTS = ['attendance.holiday_worked_days', 'attendance.weekly_off_worked_days'];

    /**
     * @var list<string>
     */
    public const ATTENDANCE_FACT_INPUTS = ['attendance.holiday_worked_days', 'attendance.weekly_off_worked_days', 'attendance.late_days', 'attendance.early_seconds'];

    /**
     * How many earlier result versions are searched for a missing day kind.
     */
    private const DAY_KIND_LOOKBACK = 20;

    public function openPeriod(string $companyId, string $periodStart, string $periodEnd, string $label): PayrollPeriod
    {
        $this->actorId();
        app(AttendancePeriodReport::class)->assertRange($periodStart, $periodEnd);
        $label = trim($label);
        if ($label === '') {
            throw ValidationException::withMessages(['label' => 'A payroll period needs a label.']);
        }
        $exists = PayrollPeriod::query()->where('company_id', $companyId)->whereDate('period_start', $periodStart)->exists();
        if ($exists) {
            throw ValidationException::withMessages(['period_start' => 'A payroll period already starts on this date.']);
        }

        return DB::transaction(function () use ($companyId, $periodStart, $periodEnd, $label): PayrollPeriod {
            $period = PayrollPeriod::query()->create([
                'company_id' => $companyId,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'label' => $label,
            ]);
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                AuditEvent::SUBJECT_PAYROLL_PERIOD,
                (string) $period->id,
                AuditEvent::ACTION_PAYROLL_PERIOD_CREATED,
                null,
                ['period_start' => $periodStart, 'period_end' => $periodEnd, 'label' => $label],
            );

            return $period;
        });
    }

    /**
     * @param  list<string>  $inputKeys
     */
    public function startRun(string $companyId, string $payrollPeriodId, array $inputKeys): PayrollRun
    {
        $actorId = $this->actorId();
        $inputKeys = array_values(array_unique($inputKeys));
        foreach ($inputKeys as $key) {
            if (! array_key_exists($key, self::ATTENDANCE_INPUTS)) {
                throw ValidationException::withMessages(['input_keys' => 'Unknown payroll input: '.$key.'.']);
            }
        }

        return DB::transaction(function () use ($companyId, $payrollPeriodId, $inputKeys, $actorId): PayrollRun {
            $period = PayrollPeriod::query()->where('company_id', $companyId)->where('id', $payrollPeriodId)->lockForUpdate()->first();
            if (! $period instanceof PayrollPeriod) {
                throw ValidationException::withMessages(['payroll_period_id' => 'The payroll period is not in this company.']);
            }
            $runs = PayrollRun::query()->where('company_id', $companyId)->where('payroll_period_id', $period->id)->orderBy('run_sequence')->get();
            if ($runs->contains(fn (PayrollRun $run): bool => $run->run_state === 'in_progress')) {
                throw ValidationException::withMessages(['payroll_period_id' => 'This payroll period already has a run in progress.']);
            }
            $run = PayrollRun::query()->create([
                'company_id' => $companyId,
                'payroll_period_id' => $period->id,
                'run_sequence' => ($runs->max('run_sequence') ?? 0) + 1,
                'run_state' => 'in_progress',
                'attendance_usage' => $inputKeys === [] ? 'declares_no_attendance' : 'uses_declared_attendance',
                'created_by_user_id' => $actorId,
                'previous_run_id' => $runs->last()?->id,
            ]);
            foreach ($inputKeys as $key) {
                PayrollRunDeclaredInput::query()->create([
                    'company_id' => $companyId,
                    'payroll_run_id' => $run->id,
                    'input_key' => $key,
                ]);
            }
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                AuditEvent::SUBJECT_PAYROLL_RUN,
                (string) $run->id,
                AuditEvent::ACTION_PAYROLL_RUN_CREATED,
                null,
                [
                    'payroll_period_id' => $period->id,
                    'run_sequence' => $run->run_sequence,
                    'run_state' => $run->run_state,
                    'attendance_usage' => $run->attendance_usage,
                    'input_keys' => $inputKeys,
                    'previous_run_id' => $run->previous_run_id,
                ],
            );

            return $run;
        });
    }

    /**
     * Copy the declared attendance counts from one exported handoff into the run.
     * A repeat with the same handoff returns the run unchanged.
     *
     * @return array{run: PayrollRun, created: bool}
     */
    public function takeAttendance(string $companyId, string $payrollRunId, string $handoffId): array
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($companyId, $payrollRunId, $handoffId, $actorId): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $run = PayrollRun::query()->where('company_id', $companyId)->where('id', $payrollRunId)->lockForUpdate()->first();
            if (! $run instanceof PayrollRun) {
                throw ValidationException::withMessages(['payroll_run_id' => 'The payroll run is not in this company.']);
            }
            if ($run->attendance_payroll_handoff_id !== null) {
                if ($run->attendance_payroll_handoff_id === $handoffId) {
                    return ['run' => $run, 'created' => false];
                }
                throw ValidationException::withMessages(['attendance_payroll_handoff_id' => 'This run already took a different attendance handoff.']);
            }
            if ($run->run_state !== 'in_progress' || $run->attendance_usage !== 'uses_declared_attendance') {
                throw ValidationException::withMessages(['payroll_run_id' => 'Only an in-progress run that declares attendance inputs can take a handoff.']);
            }
            $handoff = AttendancePayrollHandoff::query()->where('company_id', $companyId)->where('id', $handoffId)->lockForUpdate()->first();
            if (! $handoff instanceof AttendancePayrollHandoff || $handoff->handoff_state !== 'exported') {
                throw ValidationException::withMessages(['attendance_payroll_handoff_id' => 'Only an exported attendance handoff in this company can be taken.']);
            }
            $attendancePeriod = AttendancePeriod::query()->where('company_id', $companyId)->where('id', $handoff->attendance_period_id)->first();
            $payrollPeriod = PayrollPeriod::query()->where('company_id', $companyId)->where('id', $run->payroll_period_id)->first();
            if (! $attendancePeriod instanceof AttendancePeriod || $attendancePeriod->period_state !== 'finalized') {
                throw ValidationException::withMessages(['attendance_payroll_handoff_id' => 'The attendance period behind this handoff is not finalized.']);
            }
            if (! $payrollPeriod instanceof PayrollPeriod
                || ! $payrollPeriod->period_start->isSameDay($attendancePeriod->period_start)
                || ! $payrollPeriod->period_end->isSameDay($attendancePeriod->period_end)) {
                throw ValidationException::withMessages(['attendance_payroll_handoff_id' => 'The attendance period and the payroll period do not cover the same dates.']);
            }
            $keys = PayrollRunDeclaredInput::query()->where('payroll_run_id', $run->id)->pluck('input_key')->all();
            $lines = AttendancePayrollHandoffLine::query()->where('company_id', $companyId)->where('attendance_payroll_handoff_id', $handoff->id)->get();
            $workedKinds = array_intersect($keys, self::WORKED_NON_WORKING_INPUTS) === [] ? [] : $this->workedNonWorkingDayKinds($companyId, $lines);
            $values = $this->aggregate($lines, $workedKinds);
            $this->reconcile($handoff, $lines, $values, $keys, $workedKinds);
            foreach ($values as $employeeId => $employeeValues) {
                foreach ($keys as $key) {
                    PayrollRunAttendanceInput::query()->create([
                        'company_id' => $companyId,
                        'payroll_run_id' => $run->id,
                        'employee_id' => $employeeId,
                        'input_key' => $key,
                        'copied_value' => $employeeValues[$key],
                        'attendance_payroll_handoff_id' => $handoff->id,
                    ]);
                }
            }
            $run->attendance_payroll_handoff_id = $handoff->id;
            $run->attendance_taken_at = now()->utc();
            $run->save();
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'payroll_run',
                (string) $run->id,
                'payroll_attendance_taken',
                null,
                ['attendance_payroll_handoff_id' => $handoff->id, 'employee_count' => count($values), 'input_keys' => $keys, 'acting_user_id' => $actorId],
            );

            return ['run' => $run, 'created' => true];
        });
    }

    /**
     * The day kind of each non-working line the employee worked (see
     * AttendanceDayResultVersion::workedOnNonWorkingDay()). A version without a day kind, such as a
     * correction approved before day kinds were copied, takes the kind of the
     * nearest earlier version that has one.
     *
     * @param  Collection<int, AttendancePayrollHandoffLine>  $lines
     * @return array<string, string> Handoff line id => day kind.
     */
    private function workedNonWorkingDayKinds(string $companyId, Collection $lines): array
    {
        $nonWorking = $lines->where('day_class', AttendancePeriodReport::CLASS_NON_WORKING);
        $versions = AttendanceDayResultVersion::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $nonWorking->pluck('result_version_id')->unique()->values()->all())
            ->get(['id', 'day_kind', 'previous_version_id', 'selected_in_event_id', 'override_in_request_id', 'generation_kind', 'approved_non_working_outcome'])
            ->keyBy('id');
        $kinds = [];
        $pending = [];
        foreach ($versions as $version) {
            if ($version->day_kind !== null) {
                $kinds[$version->id] = $version->day_kind;
            } elseif ($version->previous_version_id !== null) {
                $pending[$version->id] = $version->previous_version_id;
            }
        }
        for ($step = 0; $pending !== [] && $step < self::DAY_KIND_LOOKBACK; $step++) {
            $earlier = AttendanceDayResultVersion::query()
                ->where('company_id', $companyId)
                ->whereIn('id', array_values(array_unique($pending)))
                ->get(['id', 'day_kind', 'previous_version_id'])
                ->keyBy('id');
            foreach ($pending as $origin => $cursor) {
                $found = $earlier->get($cursor);
                if ($found?->day_kind !== null) {
                    $kinds[$origin] = $found->day_kind;
                    unset($pending[$origin]);
                } elseif ($found?->previous_version_id !== null) {
                    $pending[$origin] = $found->previous_version_id;
                } else {
                    unset($pending[$origin]);
                }
            }
        }
        $worked = [];
        $unresolved = 0;
        foreach ($nonWorking as $line) {
            $version = $versions->get($line->result_version_id);
            if ($version === null || ! $version->workedOnNonWorkingDay()) {
                continue;
            }
            if (! isset($kinds[$version->id])) {
                $unresolved++;

                continue;
            }
            $worked[(string) $line->id] = $kinds[$version->id];
        }
        if ($unresolved > 0) {
            throw ValidationException::withMessages([
                'attendance_payroll_handoff_id' => $unresolved.' worked non-working days in this handoff have no recorded day kind, so holiday and weekly-off work cannot be counted.',
            ]);
        }

        return $worked;
    }

    /**
     * @param  Collection<int, AttendancePayrollHandoffLine>  $lines
     * @param  array<string, string>  $workedKinds
     * @return array<string, array<string, int>>
     */
    private function aggregate($lines, array $workedKinds): array
    {
        $values = [];
        foreach ($lines as $line) {
            $row = $values[$line->employee_id] ?? array_fill_keys(array_keys(self::ATTENDANCE_INPUTS), 0);
            $row['attendance.day_count']++;
            $row['attendance.late_seconds'] += $line->late_seconds ?? 0;
            $row['attendance.late_days'] += ($line->late_seconds ?? 0) > 0 ? 1 : 0;
            $row['attendance.early_seconds'] += $line->early_seconds ?? 0;
            $workedKind = $workedKinds[(string) $line->id] ?? null;
            if ($workedKind === 'holiday') {
                $row['attendance.holiday_worked_days']++;
            } elseif (in_array($workedKind, ['weekly_off', 'roster_off'], true)) {
                $row['attendance.weekly_off_worked_days']++;
            }
            $key = match ($line->day_class) {
                AttendancePeriodReport::CLASS_PRESENT => 'attendance.present_days',
                AttendancePeriodReport::CLASS_INCOMPLETE => 'attendance.absent_or_incomplete_days',
                AttendancePeriodReport::CLASS_NON_WORKING => 'attendance.non_working_days',
                AttendancePeriodReport::CLASS_LEAVE => 'attendance.leave_days',
                AttendancePeriodReport::CLASS_HALF_LEAVE => 'attendance.half_leave_days',
                default => 'attendance.other_status_days',
            };
            $row[$key]++;
            $row['attendance.leave_half_day_units'] += (int) $line->leave_half_units;
            if ($line->day_class === AttendancePeriodReport::CLASS_HALF_LEAVE && $line->incomplete) {
                $row['attendance.half_leave_incomplete_days']++;
            }
            $values[$line->employee_id] = $row;
        }
        ksort($values);

        return $values;
    }

    /**
     * @param  Collection<int, AttendancePayrollHandoffLine>  $lines
     * @param  array<string, array<string, int>>  $values
     * @param  list<string>  $keys
     * @param  array<string, string>  $workedKinds
     */
    private function reconcile(AttendancePayrollHandoff $handoff, $lines, array $values, array $keys, array $workedKinds): void
    {
        $sum = fn (string $key): int => array_sum(array_column($values, $key));
        $checks = [
            'employees' => [count($values), $handoff->employee_count],
            'days' => [$lines->count(), $handoff->line_count],
            'present' => [$sum('attendance.present_days'), $handoff->present_count],
            'absent or incomplete' => [$sum('attendance.absent_or_incomplete_days'), $handoff->incomplete_count],
            'non-working' => [$sum('attendance.non_working_days'), $handoff->non_working_count],
            'other status' => [$sum('attendance.other_status_days'), $handoff->other_status_count],
            'leave' => [$sum('attendance.leave_days'), (int) $handoff->leave_count],
            'half leave' => [$sum('attendance.half_leave_days'), (int) $handoff->half_leave_count],
            'leave half-day units' => [$sum('attendance.leave_half_day_units'), (int) $handoff->leave_half_units_total],
            'late seconds' => [$sum('attendance.late_seconds'), $handoff->late_seconds_total],
        ];
        $failed = [];
        foreach ($checks as $label => [$lineTotal, $headerTotal]) {
            if ($lineTotal !== $headerTotal) {
                $failed[] = 'The handoff '.$label.' total does not match its lines.';
            }
        }
        if (array_intersect($keys, self::ATTENDANCE_FACT_INPUTS) !== []) {
            $facts = [
                'late days' => [$sum('attendance.late_days'), $lines->filter(fn (AttendancePayrollHandoffLine $line): bool => ($line->late_seconds ?? 0) > 0)->count()],
                'early-departure seconds' => [$sum('attendance.early_seconds'), (int) $lines->sum(fn (AttendancePayrollHandoffLine $line): int => $line->early_seconds ?? 0)],
                'worked non-working days' => [$sum('attendance.holiday_worked_days') + $sum('attendance.weekly_off_worked_days'), count(array_intersect($workedKinds, ['holiday', 'weekly_off', 'roster_off']))],
            ];
            foreach ($facts as $label => [$total, $lineTotal]) {
                if ($total !== $lineTotal) {
                    $failed[] = 'The '.$label.' total does not match the handoff lines.';
                }
            }
            foreach ($values as $employeeValues) {
                if ($employeeValues['attendance.non_working_days'] < $employeeValues['attendance.holiday_worked_days'] + $employeeValues['attendance.weekly_off_worked_days']
                    || $employeeValues['attendance.late_days'] > $employeeValues['attendance.day_count']) {
                    $failed[] = 'Worked non-working days or late days exceed the handed-over days they belong to.';
                    break;
                }
            }
        }
        if ($failed !== []) {
            throw ValidationException::withMessages(['attendance_payroll_handoff_id' => $failed]);
        }
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages(['acting_user_id' => 'Payroll intake requires the acting user.']);
        }

        return $actorId;
    }
}
