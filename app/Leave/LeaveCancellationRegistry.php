<?php

namespace App\Leave;

use App\Attendance\AttendanceLocks;
use App\Attendance\LeaveImpactRegistry;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceDayResult;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\LeaveCancellationRequest;
use App\Models\LeavePosition;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Cancellation of approved leave. A request is reviewed by a separately
 * granted reviewer; only approval cancels the leave, releases its day slots
 * and reverses the original deduction once. Attendance is never recalculated
 * here: the affected calculated days are stored as a snapshot pending review.
 */
class LeaveCancellationRegistry
{
    public function __construct(private LeaveRequestRegistry $requests) {}

    public function request(string $companyId, string $leaveRequestId, string $reason): LeaveCancellationRequest
    {
        $actorId = $this->actorId();
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A cancellation request needs a reason.']);
        }

        return $this->requests->guarded(function () use ($companyId, $leaveRequestId, $reason, $actorId): LeaveCancellationRequest {
            $leave = $this->lockedLeave($companyId, $leaveRequestId);
            $linkedUser = $this->requests->linkedUser($companyId, $leave->employee_id);
            if ($actorId === $linkedUser) {
                $channel = 'self';
            } elseif (app(LeaveRequestSubmitterGrant::class)->allows($actorId, $companyId)) {
                $channel = 'assisted';
            } else {
                throw ValidationException::withMessages(['request' => 'Only the employee or an HR-assisted submitter can request cancellation of this leave.']);
            }
            if ($leave->state !== LeaveRequest::APPROVED) {
                throw ValidationException::withMessages(['request' => $leave->state === LeaveRequest::PENDING ? 'This leave is still pending. Withdraw it instead.' : 'Only approved leave can be cancelled.']);
            }
            if ($this->pending($companyId, $leave->id) instanceof LeaveCancellationRequest) {
                throw ValidationException::withMessages(['request' => 'A cancellation request for this leave is already waiting for review.']);
            }
            $this->assertNotFinalized($leave);
            $cancellation = LeaveCancellationRequest::query()->create([
                'company_id' => $companyId,
                'leave_request_id' => $leave->id,
                'employee_id' => $leave->employee_id,
                'state' => LeaveCancellationRequest::PENDING,
                'request_channel' => $channel,
                'reason' => $reason,
                'requested_by_user_id' => $actorId,
                'requested_at' => now(),
            ]);
            $this->audit($companyId, $cancellation, AuditEvent::ACTION_LEAVE_CANCELLATION_REQUESTED, null, ['leave_request_id' => $leave->id, 'request_channel' => $channel], $reason);

            return $cancellation;
        });
    }

    public function withdraw(string $companyId, string $cancellationId, string $note): LeaveCancellationRequest
    {
        $actorId = $this->actorId();
        $note = $this->note($note);

        return $this->requests->guarded(function () use ($companyId, $cancellationId, $note, $actorId): LeaveCancellationRequest {
            $cancellation = $this->lockedPending($companyId, $cancellationId);
            if ($actorId !== $cancellation->requested_by_user_id && $actorId !== $this->requests->linkedUser($companyId, $cancellation->employee_id)) {
                throw ValidationException::withMessages(['cancellation' => 'Only the employee or the original requester can withdraw this cancellation request.']);
            }
            $cancellation->forceFill(['state' => LeaveCancellationRequest::WITHDRAWN, 'closed_by_user_id' => $actorId, 'closed_at' => now(), 'close_note' => $note])->save();
            $this->audit($companyId, $cancellation, AuditEvent::ACTION_LEAVE_CANCELLATION_WITHDRAWN, ['state' => LeaveCancellationRequest::PENDING], ['state' => LeaveCancellationRequest::WITHDRAWN], $note);

            return $cancellation;
        });
    }

    public function decide(string $companyId, string $cancellationId, string $decision, string $note): LeaveCancellationRequest
    {
        $actorId = $this->actorId();
        $note = $this->note($note);
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'A decision is approved or rejected.']);
        }

        return $this->requests->guarded(function () use ($companyId, $cancellationId, $decision, $note, $actorId): LeaveCancellationRequest {
            $cancellation = $this->lockedPending($companyId, $cancellationId);
            $leave = $this->lockedLeave($companyId, $cancellation->leave_request_id);
            $refusal = match (true) {
                ! app(LeaveCancellationReviewerGrant::class)->allows($actorId, $companyId) => 'You hold no leave cancellation reviewer grant in this company.',
                $actorId === $cancellation->requested_by_user_id || $actorId === $this->requests->linkedUser($companyId, $leave->employee_id) => 'A reviewer cannot decide a cancellation they requested or one for their own leave.',
                $leave->state !== LeaveRequest::APPROVED => 'The leave request is no longer approved.',
                default => null,
            };
            if ($refusal !== null) {
                throw ValidationException::withMessages(['decision' => $refusal]);
            }
            if ($decision === 'rejected') {
                $cancellation->forceFill(['state' => LeaveCancellationRequest::REJECTED, 'closed_by_user_id' => $actorId, 'closed_at' => now(), 'close_note' => $note])->save();
                $this->audit($companyId, $cancellation, AuditEvent::ACTION_LEAVE_CANCELLATION_REJECTED, ['state' => LeaveCancellationRequest::PENDING], ['state' => LeaveCancellationRequest::REJECTED], $note);

                return $cancellation;
            }

            $position = LeavePosition::query()->where('company_id', $companyId)->whereKey($leave->leave_position_id)->lockForUpdate()->firstOrFail();
            AttendanceLocks::employee($companyId, $leave->employee_id);
            // Shared period lock, held to commit: finalize() cannot close these dates
            // between this check and the cancellation, reversal and impact writes below.
            AttendanceLocks::periodsShared($companyId);
            $this->assertNotFinalized($leave);
            $impact = $this->impact($leave);
            $cancellation->forceFill([
                'state' => LeaveCancellationRequest::APPROVED,
                'closed_by_user_id' => $actorId,
                'closed_at' => now(),
                'close_note' => $note,
                'attendance_impact' => $impact,
                'attendance_impact_state' => $impact === [] ? 'none' : 'pending_review',
            ])->save();
            $previous = $this->requests->snapshot($leave);
            $leave->forceFill(['state' => LeaveRequest::CANCELLED])->save();
            $deduction = LeavePositionMovement::query()
                ->where('company_id', $companyId)
                ->where('leave_request_id', $leave->id)
                ->whereNull('reverses_movement_id')
                ->firstOrFail();
            $reversal = LeavePositionMovement::query()->create([
                'company_id' => $companyId,
                'leave_position_id' => $position->id,
                'leave_request_id' => $leave->id,
                'reverses_movement_id' => $deduction->id,
                'amount' => (string) $deduction->amount,
                'direction' => 'credit',
                'related_reference' => 'leave_cancellation:'.$cancellation->id,
                'reason' => 'Cancelled leave request '.$leave->id,
                'acting_user_id' => $actorId,
                'recorded_at' => now(),
            ]);
            $this->audit($companyId, $cancellation, AuditEvent::ACTION_LEAVE_CANCELLATION_APPROVED, ['state' => LeaveCancellationRequest::PENDING], [
                'state' => LeaveCancellationRequest::APPROVED,
                'reversal_movement_id' => $reversal->id,
                'attendance_impact_state' => $cancellation->attendance_impact_state,
            ], $note);
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_LEAVE_REQUEST, (string) $leave->id, AuditEvent::ACTION_LEAVE_REQUEST_CANCELLED, $previous, $this->requests->snapshot($leave->refresh()) + ['leave_cancellation_request_id' => $cancellation->id], $note);
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_LEAVE_POSITION_MOVEMENT, (string) $reversal->id, AuditEvent::ACTION_LEAVE_MOVEMENT_RECORDED, null, [
                'leave_position_id' => $position->id,
                'leave_request_id' => $leave->id,
                'reverses_movement_id' => $deduction->id,
                'amount' => (string) $deduction->amount,
                'direction' => 'credit',
                'counts_toward_balance' => true,
            ], 'Cancelled leave request '.$leave->id);
            app(LeaveImpactRegistry::class)->flag($leave, 'leave_cancelled', $cancellation->id);

            return $cancellation;
        });
    }

    /**
     * @return Collection<int, LeaveCancellationRequest>
     */
    public function queue(string $companyId, string $state): Collection
    {
        return LeaveCancellationRequest::query()
            ->where('company_id', $companyId)
            ->where('state', $state)
            ->with(['leaveRequest.employee', 'leaveRequest.leaveType'])
            ->orderBy('requested_at')
            ->limit(200)
            ->get();
    }

    /**
     * @return Collection<int, LeaveCancellationRequest>
     */
    public function forLeave(LeaveRequest $leave): Collection
    {
        return LeaveCancellationRequest::query()
            ->where('company_id', $leave->company_id)
            ->where('leave_request_id', $leave->id)
            ->orderBy('requested_at')
            ->get();
    }

    public function find(string $companyId, string $cancellationId): ?LeaveCancellationRequest
    {
        return LeaveCancellationRequest::query()->where('company_id', $companyId)->whereKey($cancellationId)->first();
    }

    /**
     * Existing calculated attendance results on the chargeable dates of the
     * leave. They are flagged for controlled recalculation, not recalculated.
     *
     * @return list<array{work_date: string, current_version_id: string}>
     */
    public function impact(LeaveRequest $leave): array
    {
        $dates = LeaveRequestDay::query()
            ->where('company_id', $leave->company_id)
            ->where('leave_request_id', $leave->id)
            ->where('chargeable', true)
            ->distinct()
            ->pluck('leave_date')
            ->map(fn ($date): string => $date->toDateString())
            ->all();
        if ($dates === []) {
            return [];
        }

        return AttendanceDayResult::query()
            ->where('company_id', $leave->company_id)
            ->where('employee_id', $leave->employee_id)
            ->whereIn('work_date', $dates)
            ->orderBy('work_date')
            ->get(['work_date', 'current_version_id'])
            ->map(fn (AttendanceDayResult $result): array => ['work_date' => $result->work_date->toDateString(), 'current_version_id' => (string) $result->current_version_id])
            ->values()
            ->all();
    }

    private function pending(string $companyId, string $leaveRequestId): ?LeaveCancellationRequest
    {
        return LeaveCancellationRequest::query()
            ->where('company_id', $companyId)
            ->where('leave_request_id', $leaveRequestId)
            ->where('state', LeaveCancellationRequest::PENDING)
            ->first();
    }

    private function lockedLeave(string $companyId, string $leaveRequestId): LeaveRequest
    {
        $leave = LeaveRequest::query()->where('company_id', $companyId)->whereKey($leaveRequestId)->lockForUpdate()->first();
        if (! $leave instanceof LeaveRequest) {
            throw ValidationException::withMessages(['request' => 'This leave request does not belong to the active company.']);
        }

        return $leave;
    }

    private function lockedPending(string $companyId, string $cancellationId): LeaveCancellationRequest
    {
        $cancellation = LeaveCancellationRequest::query()->where('company_id', $companyId)->whereKey($cancellationId)->lockForUpdate()->first();
        if (! $cancellation instanceof LeaveCancellationRequest) {
            throw ValidationException::withMessages(['cancellation' => 'This cancellation request does not belong to the active company.']);
        }
        if ($cancellation->state !== LeaveCancellationRequest::PENDING) {
            throw ValidationException::withMessages(['cancellation' => 'This cancellation request is already '.$cancellation->state.'.']);
        }

        return $cancellation;
    }

    private function assertNotFinalized(LeaveRequest $leave): void
    {
        $finalized = AttendancePeriod::query()
            ->where('company_id', $leave->company_id)
            ->where('period_state', 'finalized')
            ->whereDate('period_start', '<=', $leave->end_date->toDateString())
            ->whereDate('period_end', '>=', $leave->start_date->toDateString())
            ->exists();
        if ($finalized) {
            throw ValidationException::withMessages(['request' => 'The leave dates are inside a finalized attendance period and cannot be cancelled.']);
        }
    }

    private function note(string $note): string
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'A note is required.']);
        }

        return $note;
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw new \RuntimeException('A leave cancellation action requires the acting user.');
        }

        return $actorId;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, LeaveCancellationRequest $cancellation, string $action, ?array $previous, array $new, string $reason): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_LEAVE_CANCELLATION, (string) $cancellation->id, $action, $previous, $new, $reason);
    }
}
