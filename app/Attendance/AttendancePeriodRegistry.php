<?php

namespace App\Attendance;

use App\Employees\EmploymentEligibility;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollHandoff;
use App\Models\AttendancePayrollHandoffLine;
use App\Models\AttendancePeriod;
use App\Models\AttendancePeriodEvent;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendancePeriodRegistry
{
    public function __construct(private AttendancePeriodReport $report) {}

    public function assertWritable(string $companyId, string $workDate): void
    {
        // Held until the caller's transaction ends, so finalize() cannot slip in
        // between this check and the caller's write.
        AttendanceLocks::periodsShared($companyId);
        $closed = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_start', '<=', $workDate)
            ->whereDate('period_end', '>=', $workDate)
            ->exists();
        if ($closed) {
            throw ValidationException::withMessages([
                'work_date' => 'This attendance period is finalized. Reopen it before changing results.',
            ]);
        }
    }

    public function open(string $companyId, string $periodStart, string $periodEnd): AttendancePeriod
    {
        $actorId = $this->actorId();
        $this->report->assertRange($periodStart, $periodEnd);
        app(AttendanceDayProcessor::class)->policy($companyId);

        return DB::transaction(function () use ($companyId, $periodStart, $periodEnd, $actorId): AttendancePeriod {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            DB::select('select pg_advisory_xact_lock(hashtext(?)::bigint)', ['attendance-period|'.$companyId]);
            $overlap = AttendancePeriod::query()
                ->where('company_id', $companyId)
                ->whereDate('period_start', '<=', $periodEnd)
                ->whereDate('period_end', '>=', $periodStart)
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages([
                    'period_start' => 'An attendance period already covers these dates.',
                ]);
            }
            $period = AttendancePeriod::query()->create([
                'company_id' => $companyId,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'period_state' => 'open',
            ]);
            $this->event($companyId, $period->id, 'opened', $actorId, null);

            return $period;
        });
    }

    public function finalize(string $companyId, string $periodId): AttendancePeriod
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($companyId, $periodId, $actorId): AttendancePeriod {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            AttendanceLocks::periodsExclusive($companyId);
            $period = $this->locked($companyId, $periodId);
            if ($period->period_state !== 'open') {
                throw ValidationException::withMessages([
                    'period_state' => 'Only an open attendance period can be finalized.',
                ]);
            }
            $blockers = $this->finalizationBlockers($this->report->build($companyId, $period->period_start->toDateString(), $period->period_end->toDateString()));
            if ($blockers !== []) {
                throw ValidationException::withMessages(['period_state' => $blockers]);
            }
            // Run only when the cheaper checks pass: every calculated day must still
            // match a fresh calculation. Read-only; a refusal rolls back everything.
            $freshness = app(AttendanceFreshnessCheck::class)->check($companyId, $period->period_start->toDateString(), $period->period_end->toDateString());
            $blockers = $this->freshnessBlockers($freshness);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['period_state' => $blockers]);
            }
            $period->period_state = 'finalized';
            $period->finalized_by_user_id = $actorId;
            $period->finalized_at = now()->utc();
            $period->save();
            $this->event($companyId, $period->id, 'finalized', $actorId, null);
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_period',
                (string) $period->id,
                'attendance_period_finalized',
                ['period_state' => 'open'],
                [
                    'period_state' => 'finalized',
                    'acting_user_id' => $actorId,
                    // Review only until a non-leave Keep/Supersede resolution exists (PROTECT-01A-2).
                    'correction_conflicts' => $freshness['correction_conflicts'],
                ],
            );

            return $period;
        });
    }

    /**
     * @param  array{stale: list<array<string, mixed>>, unevaluable: list<array<string, mixed>>, correction_conflicts: list<array<string, mixed>>}  $freshness
     * @return list<string>
     */
    private function freshnessBlockers(array $freshness): array
    {
        $examples = fn (array $days): string => implode('; ', array_map(
            fn (array $day): string => ($day['employee_code'] ?? $day['employee_id']).' '.$day['work_date'].' ('.implode(', ', $day['changes']).')',
            array_slice($days, 0, 5),
        ));
        $blockers = [];
        if ($freshness['stale'] !== []) {
            $blockers[] = count($freshness['stale']).' employee-days are out of date because a roster, schedule, calendar or punch changed after calculation. Run Attendance Recalculation for this period. Examples: '.$examples($freshness['stale']).'.';
        }
        if ($freshness['unevaluable'] !== []) {
            $blockers[] = count($freshness['unevaluable']).' employee-days can no longer be evaluated with the current schedule. Fix the schedule, then recalculate. Examples: '.$examples($freshness['unevaluable']).'.';
        }

        return $blockers;
    }

    /**
     * @param  array<string, mixed>  $report  The output of AttendancePeriodReport::build for the period.
     * @return list<string>
     */
    public function finalizationBlockers(array $report): array
    {
        $blockers = [];
        if ($report['totals']['processed'] === 0) {
            $blockers[] = 'This period has no attendance results.';
        }
        if ($report['missing_results'] !== []) {
            $blockers[] = count($report['missing_results']).' expected employee-days have no result.';
        }
        if ($report['pending_corrections'] !== []) {
            $blockers[] = count($report['pending_corrections']).' corrections are still waiting for a decision.';
        }
        if ($report['pending_missing_punch_requests'] !== []) {
            $blockers[] = count($report['pending_missing_punch_requests']).' missing-punch requests are still waiting for review.';
        }
        if ($report['missing_punch_conflicts'] !== []) {
            $blockers[] = count($report['missing_punch_conflicts']).' days have an approved missing-punch time and a later recorded punch on the same side.';
        }
        if ($report['unprocessed_punches'] !== []) {
            $blockers[] = count($report['unprocessed_punches']).' employee-days have punches but no result.';
        }
        if (($report['pending_leave_impacts'] ?? []) !== []) {
            $blockers[] = count($report['pending_leave_impacts']).' employee-days still need recalculation or a correction decision after a leave approval or cancellation.';
        }
        // ATT-CALC-UAT-09: an undecided punch attribution leaves its two dates unsettled.
        if (($report['pending_punch_attributions'] ?? []) !== []) {
            $blockers[] = count($report['pending_punch_attributions']).' punch attributions are still waiting for an independent decision.';
        }
        // ATT-CALC-LOGIC-05 (D1, strict): only the current version counts; a day stops
        // blocking once an approved missing-punch time gives its punch a side.
        $unclassified = array_values(array_filter($report['unclassified_punches'] ?? [], fn (array $day): bool => $day['blocking']));
        if ($unclassified !== []) {
            $examples = implode('; ', array_map(fn (array $day): string => ($day['employee_code'] ?? $day['employee_id']).' '.$day['work_date'], array_slice($unclassified, 0, 5)));
            $blockers[] = count($unclassified).' employee-days have a single punch that could not be classified as in or out. Approve a missing-punch time for the other side; a status correction alone does not resolve it. Examples:'.$examples.'.';
        }
        // ATT-FIX-01B (H8): results outside employment dates are never closed or handed off, and
        // they are not deleted or rewritten here; resolving them is a separate authorized step.
        if (($report['ineligible_results'] ?? []) !== []) {
            $examples = implode('; ', array_map(fn (array $day): string => ($day['employee_code'] ?? $day['employee_id']).' '.$day['work_date'], array_slice($report['ineligible_results'], 0, 5)));
            $blockers[] = count($report['ineligible_results']).' employee-days have attendance results outside the employment dates of the employee. They cannot be closed or handed to payroll. Examples: '.$examples.'.';
        }
        if (($report['employees_without_employment_record'] ?? []) !== []) {
            $examples = implode('; ', array_map(fn (array $row): string => $row['employee_code'] ?? $row['employee_id'], array_slice($report['employees_without_employment_record'], 0, 5)));
            $blockers[] = count($report['employees_without_employment_record']).' employees have a shift or attendance results but no recorded employment period, so their eligibility cannot be determined. Record their joining date (employment episode). Examples: '.$examples.'.';
        }
        if (($report['unscheduled_employees'] ?? []) !== []) {
            $examples = implode('; ', array_map(fn (array $row): string => ($row['employee_code'] ?? $row['employee_id']).' ('.$row['eligible_days'].' days)', array_slice($report['unscheduled_employees'], 0, 5)));
            $blockers[] = count($report['unscheduled_employees']).' employees were employed in this period but have no shift assignment or published roster, so none of their days are expected. Assign a shift, then calculate. Examples: '.$examples.'.';
        }

        return $blockers;
    }

    public function reopen(string $companyId, string $periodId, string $reason): AttendancePeriod
    {
        $actorId = $this->actorId();
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Reopening a finalized period needs a reason.',
            ]);
        }

        return DB::transaction(function () use ($companyId, $periodId, $actorId, $reason): AttendancePeriod {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $period = $this->locked($companyId, $periodId);
            if ($period->period_state !== 'finalized') {
                throw ValidationException::withMessages([
                    'period_state' => 'Only a finalized attendance period can be reopened.',
                ]);
            }
            $superseded = AttendancePayrollHandoff::query()
                ->where('company_id', $companyId)
                ->where('attendance_period_id', $period->id)
                ->where('handoff_state', 'exported')
                ->get();
            $runs = PayrollRun::query()
                ->where('company_id', $companyId)
                ->whereIn('attendance_payroll_handoff_id', $superseded->pluck('id'))
                ->lockForUpdate()
                ->get();
            if ($runs->contains(fn (PayrollRun $run): bool => $run->run_state === 'finalized')) {
                throw ValidationException::withMessages([
                    'period_state' => 'A finalized payroll run used this attendance handoff. Reopen payroll first.',
                ]);
            }
            foreach ($runs->whereIn('run_state', ['in_progress', 'draft']) as $run) {
                $run->run_state = 'superseded';
                $run->save();
                app(EmployeeAuditTrail::class)->record(
                    $companyId,
                    'payroll_run',
                    (string) $run->id,
                    'payroll_run_superseded_by_attendance_reopen',
                    ['run_state' => 'in_progress'],
                    ['run_state' => 'superseded', 'reason' => $reason],
                );
            }
            foreach ($superseded as $handoff) {
                $handoff->handoff_state = 'superseded';
                $handoff->save();
                app(EmployeeAuditTrail::class)->record(
                    $companyId,
                    'attendance_payroll_handoff',
                    (string) $handoff->id,
                    'attendance_payroll_handoff_superseded',
                    ['handoff_state' => 'exported'],
                    ['handoff_state' => 'superseded', 'reason' => $reason],
                );
            }
            $period->period_state = 'open';
            $period->reopened_by_user_id = $actorId;
            $period->reopened_at = now()->utc();
            $period->save();
            $this->event($companyId, $period->id, 'reopened', $actorId, $reason);
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_period',
                (string) $period->id,
                'attendance_period_reopened',
                ['period_state' => 'finalized'],
                ['period_state' => 'open', 'reason' => $reason, 'acting_user_id' => $actorId],
            );

            return $period;
        });
    }

    /**
     * Hand the finalized period to payroll once. A repeat returns the existing handoff.
     *
     * @return array{handoff: AttendancePayrollHandoff, created: bool}
     */
    public function export(string $companyId, string $periodId): array
    {
        $actorId = $this->actorId();

        return DB::transaction(function () use ($companyId, $periodId, $actorId): array {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            $period = $this->locked($companyId, $periodId);
            if ($period->period_state !== 'finalized') {
                throw ValidationException::withMessages([
                    'period_state' => 'Payroll handoff requires a finalized attendance period.',
                ]);
            }
            $existing = AttendancePayrollHandoff::query()
                ->where('company_id', $companyId)
                ->where('attendance_period_id', $period->id)
                ->where('handoff_state', 'exported')
                ->first();
            if ($existing instanceof AttendancePayrollHandoff) {
                return ['handoff' => $existing, 'created' => false];
            }
            $policy = app(AttendanceDayProcessor::class)->policy($companyId);
            $results = $this->report->results($companyId, $period->period_start->toDateString(), $period->period_end->toDateString());
            // ATT-FIX-01B (H8): a period finalized before this check may still hold results outside
            // employment dates; no payroll line (and so no absence deduction) is created from them.
            $ranges = app(EmploymentEligibility::class)->ranges($companyId);
            // ATT-FIX-01B2: results of an employee with no recorded employment period are refused too.
            $outside = $results->filter(fn ($result): bool => ! isset($ranges[$result->employee_id]) || ! EmploymentEligibility::covers($ranges[$result->employee_id], $result->work_date->toDateString()));
            if ($outside->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'period_state' => $outside->count().' employee-days in this period have attendance results outside the employment dates of the employee, or for an employee with no recorded employment period. Payroll handoff is refused until they are resolved.',
                ]);
            }
            $counts = array_fill_keys(AttendancePeriodReport::CLASSES, 0);
            $late = 0;
            $leaveUnits = 0;
            $effectiveLeave = $this->report->effectiveLeave($companyId, $period->period_start->toDateString(), $period->period_end->toDateString());
            $lines = [];
            foreach ($results as $result) {
                $version = $result->currentVersion;
                if (! $version instanceof AttendanceDayResultVersion) {
                    throw ValidationException::withMessages([
                        'work_date' => 'A day result in this period has no current version.',
                    ]);
                }
                $dayLeave = $effectiveLeave[$result->employee_id.'|'.$result->work_date->toDateString()] ?? null;
                $class = $this->report->effectiveDayClass($policy, $version, $dayLeave);
                $counts[$class]++;
                $late += $version->late_seconds ?? 0;
                $leaveUnits += AttendancePeriodReport::leaveHalfUnits($class);
                $lines[] = [$result, $version, $class, $dayLeave];
            }
            $handoff = AttendancePayrollHandoff::query()->create([
                'company_id' => $companyId,
                'attendance_period_id' => $period->id,
                'handoff_state' => 'exported',
                'exported_by_user_id' => $actorId,
                'exported_at' => now()->utc(),
                'employee_count' => $results->pluck('employee_id')->unique()->count(),
                'line_count' => $results->count(),
                'present_count' => $counts[AttendancePeriodReport::CLASS_PRESENT],
                'incomplete_count' => $counts[AttendancePeriodReport::CLASS_INCOMPLETE],
                'non_working_count' => $counts[AttendancePeriodReport::CLASS_NON_WORKING],
                'other_status_count' => $counts[AttendancePeriodReport::CLASS_OTHER],
                'leave_count' => $counts[AttendancePeriodReport::CLASS_LEAVE],
                'half_leave_count' => $counts[AttendancePeriodReport::CLASS_HALF_LEAVE],
                'leave_half_units_total' => $leaveUnits,
                'late_seconds_total' => $late,
            ]);
            foreach ($lines as [$result, $version, $class, $dayLeave]) {
                $leaveRequestId = in_array($class, [AttendancePeriodReport::CLASS_LEAVE, AttendancePeriodReport::CLASS_HALF_LEAVE], true) ? $this->report->leaveRequestFor($version, $dayLeave) : null;
                $secondHalf = $class === AttendancePeriodReport::CLASS_LEAVE ? $this->report->secondHalfLeaveRequestFor($leaveRequestId, $dayLeave) : null;
                AttendancePayrollHandoffLine::query()->create(($secondHalf === null ? [] : ['second_half_leave_request_id' => $secondHalf]) + [
                    'company_id' => $companyId,
                    'attendance_payroll_handoff_id' => $handoff->id,
                    'employee_id' => $result->employee_id,
                    'work_date' => $result->work_date->toDateString(),
                    'result_version_id' => $version->id,
                    'day_class' => $class,
                    'status_code' => $version->status_code,
                    'incomplete' => $version->incomplete,
                    'late_seconds' => $version->late_seconds,
                    'early_seconds' => $version->early_seconds,
                    'leave_half_units' => AttendancePeriodReport::leaveHalfUnits($class),
                    'leave_request_id' => $leaveRequestId,
                ]);
            }
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_payroll_handoff',
                (string) $handoff->id,
                'attendance_payroll_handoff_exported',
                null,
                ['attendance_period_id' => $period->id, 'line_count' => $handoff->line_count, 'employee_count' => $handoff->employee_count],
            );

            return ['handoff' => $handoff, 'created' => true];
        });
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages([
                'acting_user_id' => 'Attendance period changes require the acting user.',
            ]);
        }

        return $actorId;
    }

    private function locked(string $companyId, string $periodId): AttendancePeriod
    {
        $period = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('id', $periodId)
            ->lockForUpdate()
            ->first();
        if (! $period instanceof AttendancePeriod) {
            throw ValidationException::withMessages([
                'attendance_period_id' => 'The attendance period is not in this company.',
            ]);
        }

        return $period;
    }

    private function event(string $companyId, string $periodId, string $kind, string $actorId, ?string $reason): void
    {
        AttendancePeriodEvent::query()->create([
            'company_id' => $companyId,
            'attendance_period_id' => $periodId,
            'event_kind' => $kind,
            'acting_user_id' => $actorId,
            'reason' => $reason,
            'occurred_at' => now()->utc(),
        ]);
    }
}
