<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendanceLeaveImpact;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pending recalculation work caused by approved leave and approved
 * cancellations on days that already have a result. Rows are created in the
 * leave transaction, resolved only by a calculation that matches the current
 * leave state, and never deleted.
 */
class LeaveImpactRegistry
{
    /**
     * Flag already calculated chargeable dates. Call under the employee lock,
     * inside the leave approval or cancellation transaction.
     */
    public function flag(LeaveRequest $leave, string $source, ?string $cancellationId = null): int
    {
        if ($source === 'leave_cancelled') {
            AttendanceLeaveImpact::query()
                ->where('company_id', $leave->company_id)
                ->where('leave_request_id', $leave->id)
                ->where('source', 'leave_approved')
                ->where('state', AttendanceLeaveImpact::PENDING)
                ->update(['state' => AttendanceLeaveImpact::SUPERSEDED, 'resolution_kind' => 'superseded_by_cancellation', 'resolved_at' => now(), 'updated_at' => now()]);
        }
        $dates = LeaveRequestDay::query()
            ->where('company_id', $leave->company_id)
            ->where('leave_request_id', $leave->id)
            ->where('chargeable', true)
            ->distinct()
            ->pluck('leave_date')
            ->map(fn ($date): string => $date->toDateString())
            ->all();
        $results = $dates === [] ? collect() : AttendanceDayResult::query()
            ->where('company_id', $leave->company_id)
            ->where('employee_id', $leave->employee_id)
            ->whereIn('work_date', $dates)
            ->get(['work_date', 'current_version_id']);
        $rows = $results->map(fn (AttendanceDayResult $result): array => [
            'id' => strtoupper((string) Str::ulid()),
            'company_id' => $leave->company_id,
            'employee_id' => $leave->employee_id,
            'work_date' => $result->work_date->toDateString(),
            'leave_request_id' => $leave->id,
            'source' => $source,
            'leave_cancellation_request_id' => $cancellationId,
            'state' => AttendanceLeaveImpact::PENDING,
            'flagged_version_id' => $result->current_version_id,
            'created_at' => now(),
            'updated_at' => now(),
        ])->values()->all();

        return $rows === [] ? 0 : AttendanceLeaveImpact::query()->insertOrIgnore($rows);
    }

    /**
     * Resolve pending impacts of one employee-day that the given version now
     * satisfies: it applies an approved leave, or no longer applies a cancelled
     * one. Approved leave on a day the current schedule makes non-working cannot
     * be applied; that recalculation resolves the impact with an explicit reason,
     * while the leave snapshot, the balance and the report's mismatch warning stay.
     *
     * @param  array{user_id: string, reason: string}|null  $resolution
     */
    public function resolveAfterCalculation(string $companyId, string $employeeId, Carbon $date, AttendanceDayResultVersion $version, ?array $resolution = null): void
    {
        $pending = AttendanceLeaveImpact::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date->toDateString())
            ->where('state', AttendanceLeaveImpact::PENDING)
            ->lockForUpdate()
            ->get();
        if ($pending->isEmpty()) {
            return;
        }
        $states = LeaveRequest::query()->where('company_id', $companyId)->whereIn('id', $pending->pluck('leave_request_id')->unique())->pluck('state', 'id');
        $references = array_values(array_filter([$version->leave_request_id, $version->getAttribute('second_half_leave_request_id')]));
        $nonWorking = in_array($version->day_kind, AttendancePeriodReport::NON_WORKING_DAY_KINDS, true);
        foreach ($pending as $impact) {
            $applied = in_array($impact->leave_request_id, $references, true);
            $approved = ($states[$impact->leave_request_id] ?? null) === LeaveRequest::APPROVED;
            $onNonWorkingDay = $approved && ! $applied && $nonWorking;
            $satisfied = $approved ? ($applied || $onNonWorkingDay) : ! $applied;
            if (! $satisfied || $version->generation_kind === 'correction') {
                continue;
            }
            $superseding = $version->generation_kind === 'correction_superseded' && $resolution !== null;
            $impact->forceFill([
                'state' => AttendanceLeaveImpact::RESOLVED,
                'resolution_kind' => $superseding ? 'correction_superseded' : 'recalculated',
                'resolved_version_id' => $version->id,
                'resolved_by_user_id' => $superseding ? $resolution['user_id'] : (Auth::id() ?: null),
                'resolution_reason' => $superseding
                    ? $resolution['reason']
                    : ($onNonWorkingDay ? 'Recalculated under the current schedule: the day is '.str_replace('_', ' ', (string) $version->day_kind).', so the approved leave is not applied. The leave snapshot and balance are unchanged.' : null),
                'resolved_at' => now(),
            ])->save();
        }
    }

    public function keepCorrection(string $companyId, string $impactId, string $reason): AttendanceLeaveImpact
    {
        $actorId = $this->actorId();
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($companyId, $impactId, $reason, $actorId): AttendanceLeaveImpact {
            $impact = $this->lockedPending($companyId, $impactId);
            $this->assertConflictGrant($companyId, $actorId);
            $current = $this->currentVersion($impact);
            if ($current?->generation_kind !== 'correction') {
                throw ValidationException::withMessages(['impact' => 'Keep Correction applies only while an approved correction is the current result. Recalculate this day instead.']);
            }
            $impact->forceFill([
                'state' => AttendanceLeaveImpact::CORRECTION_KEPT,
                'resolution_kind' => 'correction_kept',
                'resolved_version_id' => $current->id,
                'resolved_by_user_id' => $actorId,
                'resolution_reason' => $reason,
                'resolved_at' => now(),
            ])->save();
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_ATTENDANCE_LEAVE_IMPACT, (string) $impact->id, AuditEvent::ACTION_LEAVE_IMPACT_CORRECTION_KEPT, ['state' => 'pending'], ['state' => 'correction_kept', 'correction_version_id' => $current->id, 'leave_incorporated' => false], $reason);

            return $impact->refresh();
        });
    }

    public function supersedeCorrection(string $companyId, string $impactId, string $reason): AttendanceLeaveImpact
    {
        $actorId = $this->actorId();
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($companyId, $impactId, $reason, $actorId): AttendanceLeaveImpact {
            $impact = $this->lockedPending($companyId, $impactId);
            $this->assertConflictGrant($companyId, $actorId);
            if ($this->currentVersion($impact)?->generation_kind !== 'correction') {
                throw ValidationException::withMessages(['impact' => 'Supersede Correction applies only while an approved correction is the current result. Recalculate this day instead.']);
            }
            $version = app(AttendanceDayProcessor::class)->supersedeCorrection($companyId, $impact->employee_id, $impact->work_date->toDateString(), ['user_id' => $actorId, 'reason' => $reason]);
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_ATTENDANCE_LEAVE_IMPACT, (string) $impact->id, AuditEvent::ACTION_LEAVE_IMPACT_CORRECTION_SUPERSEDED, ['state' => 'pending'], ['new_version_id' => $version->id, 'superseded_version_id' => $version->previous_version_id], $reason);

            return $impact->refresh();
        });
    }

    /**
     * @return Collection<int, AttendanceLeaveImpact>
     */
    public function pending(string $companyId, ?string $from = null, ?string $to = null): Collection
    {
        return AttendanceLeaveImpact::query()
            ->where('company_id', $companyId)
            ->where('state', AttendanceLeaveImpact::PENDING)
            ->when($from !== null, fn ($query) => $query->whereDate('work_date', '>=', $from))
            ->when($to !== null, fn ($query) => $query->whereDate('work_date', '<=', $to))
            ->with(['employee', 'leaveRequest.leaveType'])
            ->orderBy('work_date')
            ->orderBy('employee_id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function row(AttendanceLeaveImpact $impact): array
    {
        $current = $this->currentVersion($impact);

        return [
            'id' => $impact->id,
            'employee_id' => $impact->employee_id,
            'employee_code' => $impact->employee?->employee_code,
            'employee_name' => $impact->employee?->display_name,
            'work_date' => $impact->work_date->toDateString(),
            'leave_request_id' => $impact->leave_request_id,
            'leave_type_name' => $impact->leaveRequest?->leaveType?->name,
            'leave_state' => $impact->leaveRequest?->state,
            'source' => $impact->source,
            'state' => $impact->state,
            'blocked_by_correction' => $impact->state === AttendanceLeaveImpact::PENDING && $current?->generation_kind === 'correction',
            'flagged_version_id' => $impact->flagged_version_id,
            'current_version_id' => $current?->id,
            'resolution_kind' => $impact->resolution_kind,
            'resolved_version_id' => $impact->resolved_version_id,
            'resolution_reason' => $impact->resolution_reason,
            'resolved_at' => $impact->resolved_at?->toIso8601String(),
        ];
    }

    private function currentVersion(AttendanceLeaveImpact $impact): ?AttendanceDayResultVersion
    {
        $pointer = AttendanceDayResult::query()
            ->where('company_id', $impact->company_id)
            ->where('employee_id', $impact->employee_id)
            ->whereDate('work_date', $impact->work_date->toDateString())
            ->first();

        return $pointer === null ? null : AttendanceDayResultVersion::query()->find($pointer->current_version_id);
    }

    /**
     * The employee lock is taken before the impact row, the same order as the
     * leave and calculation paths.
     */
    private function lockedPending(string $companyId, string $impactId): AttendanceLeaveImpact
    {
        $employeeId = AttendanceLeaveImpact::query()->where('company_id', $companyId)->whereKey($impactId)->value('employee_id');
        if (is_string($employeeId)) {
            AttendanceLocks::employee($companyId, $employeeId);
        }
        $impact = AttendanceLeaveImpact::query()->where('company_id', $companyId)->whereKey($impactId)->lockForUpdate()->first();
        if (! $impact instanceof AttendanceLeaveImpact) {
            throw ValidationException::withMessages(['impact' => 'This leave impact does not belong to the active company.']);
        }
        if ($impact->state !== AttendanceLeaveImpact::PENDING) {
            throw ValidationException::withMessages(['impact' => 'This leave impact is already '.$impact->state.'.']);
        }

        return $impact;
    }

    private function assertConflictGrant(string $companyId, string $actorId): void
    {
        $granted = AttendancePayrollActionGrant::query()
            ->where('company_id', $companyId)
            ->where('user_id', $actorId)
            ->where('action_key', AttendancePayrollActionGrant::RESOLVE_LEAVE_CONFLICT)
            ->exists();
        if (! $granted) {
            throw ValidationException::withMessages(['impact' => 'Resolving a leave and correction conflict needs the resolve_attendance_leave_conflict grant.']);
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        return $reason;
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw new \RuntimeException('A leave impact action requires the acting user.');
        }

        return $actorId;
    }
}
