<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceCorrectionValue;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceCorrectionRegistry
{
    public function __construct(private AttendanceDayProcessor $processor) {}

    public function submit(string $companyId, string $employeeId, string $workDate, string $requestedStatus, string $reason): AttendanceCorrection
    {
        $actorId = $this->actorId();
        $policy = $this->processor->policy($companyId);
        if (! $policy->allowsStatusCorrection()) {
            throw ValidationException::withMessages([
                'field_key' => 'This company has not allowed a status correction.',
            ]);
        }
        $requestedStatus = trim($requestedStatus);
        $reason = trim($reason);
        if ($requestedStatus === '' || $reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A correction needs a status and a reason.',
            ]);
        }
        app(AttendancePeriodRegistry::class)->assertWritable($companyId, $workDate);
        $pointer = $this->pointer($companyId, $employeeId, $workDate);
        $current = AttendanceDayResultVersion::query()->find($pointer->current_version_id);
        if (! $current instanceof AttendanceDayResultVersion) {
            throw ValidationException::withMessages([
                'work_date' => 'The current day result is missing.',
            ]);
        }
        // ATT-CALC-LOGIC-09 (strict D1): a correction would become the current result and
        // block both missing-punch requests and recalculation, leaving the unclassified punch
        // unresolvable. Only the current version is checked; history is never consulted.
        if ($current->getAttribute('unclassified_event_id') !== null) {
            throw ValidationException::withMessages([
                'work_date' => 'This day\'s single electronic punch is unclassified. Resolve it first with an approved missing-punch request for the other side; a status correction can follow once the punch has a side.',
            ]);
        }

        return DB::transaction(function () use ($companyId, $employeeId, $workDate, $requestedStatus, $reason, $actorId, $current): AttendanceCorrection {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            // Re-checked inside the write transaction so the shared period lock is held
            // until the pending correction (a finalization blocker) is committed.
            app(AttendancePeriodRegistry::class)->assertWritable($companyId, $workDate);
            $correction = AttendanceCorrection::query()->create([
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'work_date' => $workDate,
                'field_key' => 'status_code',
                'correction_state' => 'submitted',
                'reason' => $reason,
                'requested_by_user_id' => $actorId,
                'result_version_id' => $current->id,
                'requested_at' => now()->utc(),
            ]);
            $this->value($companyId, $correction->id, 'original', $current->status_code);
            $this->value($companyId, $correction->id, 'requested', $requestedStatus);
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_correction',
                (string) $correction->id,
                'attendance_correction_submitted',
                ['status_code' => $current->status_code],
                ['status_code' => $requestedStatus, 'employee_id' => $employeeId, 'work_date' => $workDate],
            );

            return $correction;
        });
    }

    public function decide(string $companyId, string $correctionId, string $decision): AttendanceCorrection
    {
        $actorId = $this->actorId();
        // ATT-FIX-01C (H9): deciding needs the dedicated grant in this company, whatever the route.
        if (! app(AttendancePayrollActionGrantCheck::class)->allows($actorId, $companyId, AttendancePayrollActionGrant::DECIDE_ATTENDANCE_CORRECTION)) {
            throw new AuthorizationException('Deciding an attendance correction needs the decide_attendance_correction grant for the active company.');
        }
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'decision' => 'The decision must approve or reject the correction.',
            ]);
        }
        $correction = AttendanceCorrection::query()
            ->where('company_id', $companyId)
            ->where('id', $correctionId)
            ->first();
        if (! $correction instanceof AttendanceCorrection || $correction->correction_state !== 'submitted') {
            throw ValidationException::withMessages([
                'correction_id' => 'There is no submitted correction to decide.',
            ]);
        }
        app(AttendancePeriodRegistry::class)->assertWritable($companyId, $correction->work_date->toDateString());

        $decided = DB::transaction(function () use ($companyId, $correctionId, $correction, $decision, $actorId): ?AttendanceCorrection {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");
            AttendanceLocks::employee($companyId, $correction->employee_id);
            app(AttendancePeriodRegistry::class)->assertWritable($companyId, $correction->work_date->toDateString());
            $correction = AttendanceCorrection::query()
                ->where('company_id', $companyId)
                ->where('id', $correctionId)
                ->lockForUpdate()
                ->first();
            if (! $correction instanceof AttendanceCorrection || $correction->correction_state !== 'submitted') {
                throw ValidationException::withMessages([
                    'correction_id' => 'There is no submitted correction to decide.',
                ]);
            }
            if ($correction->requested_by_user_id === $actorId) {
                return null;
            }
            $pointer = $this->pointer($companyId, $correction->employee_id, $correction->work_date->toDateString());
            if ($pointer->current_version_id !== $correction->result_version_id) {
                throw ValidationException::withMessages([
                    'work_date' => 'The day result changed after this correction was submitted.',
                ]);
            }
            $correction->decided_by_user_id = $actorId;
            $correction->decided_at = now()->utc();
            if ($decision === 'rejected') {
                $correction->correction_state = 'rejected';
                $correction->save();
                app(EmployeeAuditTrail::class)->record(
                    $companyId,
                    'attendance_correction',
                    (string) $correction->id,
                    'attendance_correction_rejected',
                    ['correction_state' => 'submitted'],
                    ['correction_state' => 'rejected'],
                );

                return $correction;
            }

            $source = AttendanceDayResultVersion::query()->find($correction->result_version_id);
            $requested = AttendanceCorrectionValue::query()
                ->where('attendance_correction_id', $correction->id)
                ->where('value_stage', 'requested')
                ->first();
            if (! $source instanceof AttendanceDayResultVersion || ! $requested instanceof AttendanceCorrectionValue) {
                throw ValidationException::withMessages([
                    'correction_id' => 'The correction is missing its source result or requested value.',
                ]);
            }
            $this->value($companyId, $correction->id, 'approved', $requested->field_value);
            $secondHalfLeave = $source->getAttribute('second_half_leave_request_id');
            $outcome = $this->processor->policy($companyId)->nonWorkingOutcome($source->day_kind, $requested->field_value);
            // ATT-CALC-LOGIC-03: the correction keeps the source's single-punch evidence. Like
            // second_half_leave_request_id, the keys are written only when set, so a database
            // without these columns keeps working for every existing result.
            $singlePunch = array_filter([
                'unclassified_event_id' => $source->getAttribute('unclassified_event_id'),
                'single_punch_basis' => $source->getAttribute('single_punch_basis'),
            ], fn ($value): bool => $value !== null);
            $version = AttendanceDayResultVersion::query()->create($singlePunch + ($secondHalfLeave === null ? [] : ['second_half_leave_request_id' => $secondHalfLeave]) + ($outcome === null ? [] : ['approved_non_working_outcome' => $outcome]) + [
                'company_id' => $companyId,
                'employee_id' => $source->employee_id,
                'work_date' => $source->work_date->toDateString(),
                'shift_version_id' => $source->shift_version_id,
                'status_code' => $requested->field_value,
                'incomplete' => $source->incomplete,
                'late_seconds' => $source->late_seconds,
                'early_seconds' => $source->early_seconds,
                'selected_in_event_id' => $source->selected_in_event_id,
                'selected_out_event_id' => $source->selected_out_event_id,
                'generation_kind' => 'correction',
                'correction_id' => $correction->id,
                'previous_version_id' => $source->id,
                'roster_source_day_id' => $source->roster_source_day_id,
                'override_in_at' => $source->override_in_at,
                'override_out_at' => $source->override_out_at,
                'override_in_request_id' => $source->override_in_request_id,
                'override_out_request_id' => $source->override_out_request_id,
                'day_kind' => $source->day_kind,
                'leave_request_id' => $source->leave_request_id,
                'leave_portion' => $source->leave_portion,
                'calculated_at' => now()->utc(),
            ]);
            $this->value($companyId, $correction->id, 'final', $version->status_code);
            $pointer->current_version_id = $version->id;
            $pointer->save();
            $correction->correction_state = 'applied';
            $correction->applied_version_id = $version->id;
            $correction->save();
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_correction',
                (string) $correction->id,
                'attendance_correction_applied',
                ['status_code' => $source->status_code, 'result_version_id' => $source->id],
                ['status_code' => $version->status_code, 'result_version_id' => $version->id] + ($outcome === null ? [] : ['approved_non_working_outcome' => $outcome]),
            );

            return $correction;
        });
        if ($decided === null) {
            app(EmployeeAuditTrail::class)->record(
                $companyId,
                'attendance_correction',
                $correctionId,
                'attendance_correction_self_review_refused',
                null,
                ['decision' => $decision, 'acting_user_id' => $actorId],
            );
            throw ValidationException::withMessages([
                'correction_id' => 'The requester cannot decide their own correction.',
            ]);
        }

        return $decided;
    }

    /**
     * ATT-FIX-01C (H9): submitted corrections of one company, oldest first, with the original and
     * requested status, so an independent decider can judge them without punch-recording access.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pending(string $companyId): Collection
    {
        $corrections = AttendanceCorrection::query()
            ->where('company_id', $companyId)
            ->where('correction_state', 'submitted')
            ->orderBy('requested_at')
            ->orderBy('id')
            ->get();
        $values = AttendanceCorrectionValue::query()
            ->where('company_id', $companyId)
            ->whereIn('attendance_correction_id', $corrections->pluck('id'))
            ->whereIn('value_stage', ['original', 'requested'])
            ->get()
            ->groupBy('attendance_correction_id');
        $employees = Employee::query()->where('company_id', $companyId)->whereIn('id', $corrections->pluck('employee_id'))->get()->keyBy('id');
        $requesters = User::query()->whereIn('id', $corrections->pluck('requested_by_user_id'))->pluck('name', 'id');

        return $corrections->map(function (AttendanceCorrection $correction) use ($values, $employees, $requesters): array {
            $stage = fn (string $name): ?string => $values->get($correction->id)?->firstWhere('value_stage', $name)?->field_value;

            return [
                'id' => $correction->id,
                'employee_id' => $correction->employee_id,
                'employee_code' => $employees->get($correction->employee_id)?->employee_code,
                'display_name' => $employees->get($correction->employee_id)?->display_name,
                'work_date' => $correction->work_date?->toDateString(),
                'original_status_code' => $stage('original'),
                'requested_status_code' => $stage('requested'),
                'reason' => $correction->reason,
                'requested_by_user_id' => $correction->requested_by_user_id,
                'requested_by_name' => $requesters->get($correction->requested_by_user_id),
            ];
        });
    }

    private function pointer(string $companyId, string $employeeId, string $workDate): AttendanceDayResult
    {
        $pointer = AttendanceDayResult::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $workDate)
            ->first();
        if (! $pointer instanceof AttendanceDayResult) {
            throw ValidationException::withMessages([
                'work_date' => 'Calculate the day before correcting it.',
            ]);
        }

        return $pointer;
    }

    private function value(string $companyId, string $correctionId, string $stage, ?string $fieldValue): void
    {
        AttendanceCorrectionValue::query()->create([
            'company_id' => $companyId,
            'attendance_correction_id' => $correctionId,
            'value_stage' => $stage,
            'field_key' => 'status_code',
            'field_value' => $fieldValue,
        ]);
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw ValidationException::withMessages([
                'acting_user_id' => 'A correction requires the acting user.',
            ]);
        }

        return $actorId;
    }
}
