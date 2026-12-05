<?php

namespace App\Leave;

use AppmployeesmploymentEligibility;
use App\Attendance\AttendanceLocks;
use App\Attendance\LeaveImpactRegistry;
use App\Audit\EmployeeAuditTrail;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Employees\EmploymentEligibility;
use App\Models\Employee;
use App\Models\LeaveApprovalSetting;
use App\Models\LeaveCancellationRequest;
use App\Models\LeavePosition;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApproval;
use App\Models\LeaveRequestDay;
use App\Models\LeaveType;
use App\Models\ShiftAssignmentCandidate;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave applications against confirmed balances. A pending request reserves
 * its chargeable days; final approval writes one debit on the confirmed
 * position. Every write runs under the position lock and finishes by checking
 * the deferred request-consistency constraint.
 */
class LeaveRequestRegistry
{
    public function __construct(private LeaveChargeableDays $chargeableDays) {}

    /**
     * @param  array{employee_id?: ?string, leave_type_id: string, start_date: string, end_date: string, day_portion: string, reason: string}  $input
     */
    public function submit(string $companyId, array $input, string $channel): LeaveRequest
    {
        $actorId = $this->actorId();
        $employeeId = $channel === 'self' ? $this->linkedEmployee($companyId, $actorId) : $this->assistedEmployee($companyId, $actorId, (string) ($input['employee_id'] ?? ''));
        $from = $this->date($input['start_date'], 'start_date');
        $to = $this->date($input['end_date'], 'end_date');
        if ($to->lessThan($from)) {
            throw ValidationException::withMessages(['end_date' => 'The leave must end on or after its first day.']);
        }
        $portion = $input['day_portion'];
        if ($portion !== 'full' && ! $from->equalTo($to)) {
            throw ValidationException::withMessages(['day_portion' => 'A half-day request covers a single date.']);
        }
        $reason = trim($input['reason']);

        return $this->guarded(function () use ($companyId, $employeeId, $input, $from, $to, $portion, $reason, $channel, $actorId): LeaveRequest {
            $this->lockSchedule($companyId, $employeeId, $from, $to);
            // ATT-FIX-03 (H8-F1): every date of the request must be inside employment. Checked after
            // the employee row is share-locked, so a concurrent episode change is either seen or waits.
            $this->assertEmployed($companyId, $employeeId, $from, $to, 'start_date', 'The leave includes dates outside employment:');
            $type = LeaveType::query()->where('company_id', $companyId)->whereKey($input['leave_type_id'])->first();
            if (! $type instanceof LeaveType) {
                throw ValidationException::withMessages(['leave_type_id' => 'The leave type must belong to the active company.']);
            }
            if ($type->status !== 'Active') {
                throw ValidationException::withMessages(['leave_type_id' => 'This leave type is withdrawn and accepts no new applications.']);
            }
            $position = $this->position($companyId, $employeeId, $type->id, $from, $to);
            $setting = LeaveApprovalSetting::query()->find($companyId);
            if (! $setting instanceof LeaveApprovalSetting) {
                throw ValidationException::withMessages(['leave_type_id' => 'Leave approval levels are not configured for this company.']);
            }
            $this->assertNotFinalized($companyId, $from, $to);
            $slots = $this->slots($this->chargeableDays->classify($companyId, $employeeId, $from, $to), $portion);
            $requested = $this->days($slots);
            if (bccomp($requested, '0', 1) <= 0) {
                throw ValidationException::withMessages(['start_date' => 'The selected dates contain no chargeable working day.']);
            }
            $this->assertNoOverlap($companyId, $employeeId, $slots);
            $this->assertCovered($position, $requested, null);

            $request = LeaveRequest::query()->create([
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'leave_type_id' => $type->id,
                'leave_position_id' => $position->id,
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
                'day_portion' => $portion,
                'requested_days' => $requested,
                'reason' => $reason,
                'state' => LeaveRequest::PENDING,
                'required_levels' => $setting->approval_levels,
                'approved_levels' => 0,
                'submission_channel' => $channel,
                'submitted_by_user_id' => $actorId,
                'submitted_at' => now(),
            ]);
            LeaveRequestDay::query()->insert(array_map(fn (array $slot): array => $slot + [
                'company_id' => $companyId,
                'leave_request_id' => $request->id,
                'employee_id' => $employeeId,
                'active' => true,
                'created_at' => now(),
            ], $slots));
            $this->audit($companyId, $request, AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTED, null, $this->snapshot($request), $reason);

            return $request;
        });
    }

    public function decide(string $companyId, string $requestId, string $decision, string $note): LeaveRequest
    {
        $actorId = $this->actorId();
        $note = trim($note);
        if (! in_array($decision, ['approved', 'rejected'], true) || $note === '') {
            throw ValidationException::withMessages(['decision' => 'A decision is approved or rejected, with a note.']);
        }

        return $this->guarded(function () use ($companyId, $requestId, $decision, $note, $actorId): LeaveRequest {
            $request = $this->lockedRequest($companyId, $requestId);
            $level = $request->approved_levels + 1;
            $this->assertApprover($request, $actorId, $level);
            $position = LeavePosition::query()->where('company_id', $companyId)->whereKey($request->leave_position_id)->lockForUpdate()->firstOrFail();
            AttendanceLocks::employee($companyId, $request->employee_id);
            $previous = $this->snapshot($request);
            LeaveRequestApproval::query()->create([
                'company_id' => $companyId,
                'leave_request_id' => $request->id,
                'approval_level' => $level,
                'decision' => $decision,
                'note' => $note,
                'acted_by_user_id' => $actorId,
                'acted_at' => now(),
                'created_at' => now(),
            ]);
            if ($decision === 'rejected') {
                $request->forceFill(['state' => LeaveRequest::REJECTED, 'closed_by_user_id' => $actorId, 'closed_at' => now(), 'close_note' => $note])->save();
                $this->audit($companyId, $request, AuditEvent::ACTION_LEAVE_REQUEST_REJECTED, $previous, $this->snapshot($request) + ['approval_level' => $level], $note);

                return $request;
            }
            // ATT-FIX-03-F1 (D-H8-01): every affirmative approval, intermediate or final, re-checks
            // employment after share-locking the employee row (episode changes lock it exclusively).
            // A refusal rolls back this approval: the request stays pending at its current level, with
            // no balance deduction and no attendance impact; it can still be rejected or withdrawn.
            Employee::query()->where('company_id', $companyId)->whereKey($request->employee_id)->sharedLock()->first();
            $this->assertEmployed($companyId, $request->employee_id, $request->start_date, $request->end_date, 'decision', 'This leave cannot be approved because it now includes dates outside employment:');
            if ($level < $request->required_levels) {
                $request->forceFill(['approved_levels' => $level])->save();
                $this->audit($companyId, $request, AuditEvent::ACTION_LEAVE_REQUEST_STEP_APPROVED, $previous, $this->snapshot($request) + ['approval_level' => $level], $note);

                return $request;
            }
            // Shared period lock, held to commit: finalize() cannot close these dates
            // between this check and the approval, deduction and impact writes below.
            AttendanceLocks::periodsShared($companyId);
            $this->assertNotFinalized($companyId, $request->start_date, $request->end_date);
            $this->assertCovered($position, (string) $request->requested_days, $request->id);
            $request->forceFill(['state' => LeaveRequest::APPROVED, 'approved_levels' => $level, 'closed_by_user_id' => $actorId, 'closed_at' => now(), 'close_note' => $note])->save();
            $deduction = LeavePositionMovement::query()->create([
                'company_id' => $companyId,
                'leave_position_id' => $position->id,
                'leave_request_id' => $request->id,
                'amount' => (string) $request->requested_days,
                'direction' => 'debit',
                'related_reference' => 'leave_request:'.$request->id,
                'reason' => 'Approved leave request '.$request->id,
                'acting_user_id' => $actorId,
                'recorded_at' => now(),
            ]);
            $this->audit($companyId, $request, AuditEvent::ACTION_LEAVE_REQUEST_APPROVED, $previous, $this->snapshot($request) + ['approval_level' => $level, 'deduction_movement_id' => $deduction->id], $note);
            app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_LEAVE_POSITION_MOVEMENT, (string) $deduction->id, AuditEvent::ACTION_LEAVE_MOVEMENT_RECORDED, null, [
                'leave_position_id' => $position->id,
                'leave_request_id' => $request->id,
                'amount' => (string) $request->requested_days,
                'direction' => 'debit',
                'counts_toward_balance' => true,
            ], 'Approved leave request '.$request->id);
            app(LeaveImpactRegistry::class)->flag($request, 'leave_approved');

            return $request;
        });
    }

    public function withdraw(string $companyId, string $requestId, string $note): LeaveRequest
    {
        $actorId = $this->actorId();
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'A withdrawal needs a note.']);
        }

        return $this->guarded(function () use ($companyId, $requestId, $note, $actorId): LeaveRequest {
            $request = $this->lockedRequest($companyId, $requestId);
            if ($actorId !== $request->submitted_by_user_id && $actorId !== $this->linkedUser($companyId, $request->employee_id)) {
                throw ValidationException::withMessages(['request' => 'Only the employee or the original submitter can withdraw this request.']);
            }
            LeavePosition::query()->where('company_id', $companyId)->whereKey($request->leave_position_id)->lockForUpdate()->firstOrFail();
            $previous = $this->snapshot($request);
            $request->forceFill(['state' => LeaveRequest::WITHDRAWN, 'closed_by_user_id' => $actorId, 'closed_at' => now(), 'close_note' => $note])->save();
            $this->audit($companyId, $request, AuditEvent::ACTION_LEAVE_REQUEST_WITHDRAWN, $previous, $this->snapshot($request), $note);

            return $request;
        });
    }

    /**
     * @return Collection<int, LeaveRequest>
     */
    public function forEmployee(string $companyId, string $userId): Collection
    {
        return LeaveRequest::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $this->linkedEmployee($companyId, $userId))
            ->orderByDesc('start_date')
            ->orderByDesc('submitted_at')
            ->get();
    }

    /**
     * Pending requests waiting at one of the given levels.
     *
     * @param  list<int>  $levels
     * @return Collection<int, LeaveRequest>
     */
    public function queue(string $companyId, array $levels): Collection
    {
        return LeaveRequest::query()
            ->where('company_id', $companyId)
            ->where('state', LeaveRequest::PENDING)
            ->whereIn(DB::raw('approved_levels + 1'), $levels)
            ->with(['employee', 'leaveType'])
            ->orderBy('submitted_at')
            ->get();
    }

    /**
     * Company leave overview for HR readers.
     *
     * @param  array{employee_id?: ?string, state?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function overview(string $companyId, array $filters): LengthAwarePaginator
    {
        return LeaveRequest::query()
            ->where('company_id', $companyId)
            ->when(($filters['employee_id'] ?? null) !== null, fn ($query) => $query->where('employee_id', $filters['employee_id']))
            ->when(($filters['state'] ?? null) !== null, fn ($query) => $query->where('state', $filters['state']))
            ->when(($filters['from'] ?? null) !== null, fn ($query) => $query->whereDate('end_date', '>=', $filters['from']))
            ->when(($filters['to'] ?? null) !== null, fn ($query) => $query->whereDate('start_date', '<=', $filters['to']))
            ->with(['employee', 'leaveType'])
            ->orderByDesc('start_date')
            ->orderByDesc('submitted_at')
            ->paginate(25);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(LeaveRequest $request): array
    {
        $approvals = LeaveRequestApproval::query()
            ->where('company_id', $request->company_id)
            ->where('leave_request_id', $request->id)
            ->orderBy('approval_level')
            ->get();
        $cancellations = LeaveCancellationRequest::query()
            ->where('company_id', $request->company_id)
            ->where('leave_request_id', $request->id)
            ->orderBy('requested_at')
            ->get();
        $names = User::query()
            ->whereIn('id', array_filter([
                $request->submitted_by_user_id,
                $request->closed_by_user_id,
                ...$approvals->pluck('acted_by_user_id')->all(),
                ...$cancellations->pluck('requested_by_user_id')->all(),
                ...$cancellations->pluck('closed_by_user_id')->all(),
            ]))
            ->pluck('name', 'id');

        return $this->snapshot($request) + [
            'cancellations' => $cancellations->map(fn (LeaveCancellationRequest $cancellation): array => [
                'id' => $cancellation->id,
                'state' => $cancellation->state,
                'request_channel' => $cancellation->request_channel,
                'reason' => $cancellation->reason,
                'requested_by_user_id' => $cancellation->requested_by_user_id,
                'requested_by_name' => $names[$cancellation->requested_by_user_id] ?? null,
                'requested_at' => $cancellation->requested_at?->toIso8601String(),
                'closed_by_user_id' => $cancellation->closed_by_user_id,
                'closed_by_name' => $cancellation->closed_by_user_id === null ? null : ($names[$cancellation->closed_by_user_id] ?? null),
                'closed_at' => $cancellation->closed_at?->toIso8601String(),
                'close_note' => $cancellation->close_note,
                'attendance_impact' => $cancellation->attendance_impact,
                'attendance_impact_state' => $cancellation->attendance_impact_state,
            ])->values()->all(),
            'submitted_by_name' => $names[$request->submitted_by_user_id] ?? null,
            'closed_by_name' => $request->closed_by_user_id === null ? null : ($names[$request->closed_by_user_id] ?? null),
            'days' => LeaveRequestDay::query()
                ->where('company_id', $request->company_id)
                ->where('leave_request_id', $request->id)
                ->orderBy('leave_date')
                ->orderBy('slot')
                ->get()
                ->map(fn (LeaveRequestDay $day): array => [
                    'leave_date' => $day->leave_date->toDateString(),
                    'slot' => $day->slot,
                    'day_kind' => $day->day_kind,
                    'chargeable' => $day->chargeable,
                    'amount' => (string) $day->amount,
                    'active' => $day->active,
                ])->all(),
            'approvals' => $approvals
                ->map(fn (LeaveRequestApproval $approval): array => [
                    'approval_level' => $approval->approval_level,
                    'decision' => $approval->decision,
                    'note' => $approval->note,
                    'acted_by_user_id' => $approval->acted_by_user_id,
                    'acted_by_name' => $names[$approval->acted_by_user_id] ?? null,
                    'acted_at' => $approval->acted_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(LeaveRequest $request): array
    {
        return [
            'id' => $request->id,
            'employee_id' => $request->employee_id,
            'employee_code' => $request->employee?->employee_code,
            'employee_name' => $request->employee?->display_name,
            'leave_type_id' => $request->leave_type_id,
            'leave_type_name' => $request->leaveType?->name,
            'leave_position_id' => $request->leave_position_id,
            'start_date' => $request->start_date->toDateString(),
            'end_date' => $request->end_date->toDateString(),
            'day_portion' => $request->day_portion,
            'requested_days' => (string) $request->requested_days,
            'reason' => $request->reason,
            'state' => $request->state,
            'required_levels' => $request->required_levels,
            'approved_levels' => $request->approved_levels,
            'submission_channel' => $request->submission_channel,
            'submitted_by_user_id' => $request->submitted_by_user_id,
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'closed_by_user_id' => $request->closed_by_user_id,
            'closed_at' => $request->closed_at?->toIso8601String(),
            'close_note' => $request->close_note,
        ];
    }

    public function find(string $companyId, string $requestId): ?LeaveRequest
    {
        return LeaveRequest::query()->where('company_id', $companyId)->whereKey($requestId)->first();
    }

    public function linkedUser(string $companyId, string $employeeId): ?string
    {
        return CompanyMembership::query()->where('company_id', $companyId)->where('employee_id', $employeeId)->value('user_id');
    }

    public function linkedEmployee(string $companyId, string $userId): string
    {
        $employeeId = CompanyMembership::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->value('employee_id');
        if (! is_string($employeeId) || $employeeId === '') {
            throw ValidationException::withMessages(['employee_id' => 'Your account is not linked to an employee record in this company.']);
        }

        return $employeeId;
    }

    private function assistedEmployee(string $companyId, string $actorId, string $employeeId): string
    {
        if ($employeeId === '' || ! Employee::query()->where('company_id', $companyId)->whereKey($employeeId)->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'The employee must belong to the active company.']);
        }
        if ($this->linkedUser($companyId, $employeeId) === $actorId) {
            throw ValidationException::withMessages(['employee_id' => 'Submit your own leave through self-service.']);
        }

        return $employeeId;
    }

    /**
     * Share-lock the company (calendar and setup changes), the employee
     * (assignment changes), the attendance policy and the roster entries in
     * range, so the day snapshot reflects one consistent schedule.
     */
    private function assertEmployed(string $companyId, string $employeeId, Carbon $from, Carbon $to, string $field, string $subject): void
    {
        $outside = app(EmploymentEligibility::class)->outside($companyId, [$employeeId => EmploymentEligibility::datesBetween($from, $to)]);
        if ($outside !== []) {
            $code = (string) Employee::query()->where('company_id', $companyId)->whereKey($employeeId)->value('employee_code');
            throw ValidationException::withMessages([$field => EmploymentEligibility::message($subject, $outside, [$employeeId => $code])]);
        }
    }

    private function lockSchedule(string $companyId, string $employeeId, Carbon $from, Carbon $to): void
    {
        Company::query()->whereKey($companyId)->sharedLock()->first();
        Employee::query()->where('company_id', $companyId)->whereKey($employeeId)->sharedLock()->first();
        AttendancePolicy::query()->where('company_id', $companyId)->sharedLock()->first();
        ShiftAssignmentCandidate::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('candidate_kind', 'roster')
            ->whereDate('roster_work_date', '>=', $from->toDateString())
            ->whereDate('roster_work_date', '<=', $to->toDateString())
            ->sharedLock()
            ->get(['id']);
    }

    private function position(string $companyId, string $employeeId, string $leaveTypeId, Carbon $from, Carbon $to): LeavePosition
    {
        $covering = LeavePosition::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('status', LeavePosition::STATUS_CONFIRMED)
            ->whereDate('period_start', '<=', $from->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->lockForUpdate()
            ->first();
        if (! $covering instanceof LeavePosition) {
            throw ValidationException::withMessages(['leave_type_id' => 'No confirmed leave balance covers the requested dates.']);
        }
        if ($covering->period_end->lessThan($to)) {
            throw ValidationException::withMessages(['end_date' => 'The request crosses the end of the confirmed balance period on '.$covering->period_end->toDateString().'. Submit separate applications.']);
        }

        return $covering;
    }

    /**
     * @param  list<array{leave_date: string, day_kind: string}>  $days
     * @return list<array{leave_date: string, slot: string, day_kind: string, chargeable: bool, amount: string}>
     */
    private function slots(array $days, string $portion): array
    {
        $slots = [];
        foreach ($days as $day) {
            foreach ($portion === 'full' ? ['first_half', 'second_half'] : [$portion] as $slot) {
                $chargeable = $day['day_kind'] === 'working';
                $slots[] = ['leave_date' => $day['leave_date'], 'slot' => $slot, 'day_kind' => $day['day_kind'], 'chargeable' => $chargeable, 'amount' => $chargeable ? '0.5' : '0'];
            }
        }

        return $slots;
    }

    /**
     * @param  list<array{amount: string}>  $slots
     */
    private function days(array $slots): string
    {
        return array_reduce($slots, fn (string $total, array $slot): string => bcadd($total, $slot['amount'], 1), '0.0');
    }

    /**
     * @param  list<array{leave_date: string, slot: string, chargeable: bool}>  $slots
     */
    private function assertNoOverlap(string $companyId, string $employeeId, array $slots): void
    {
        $chargeable = array_values(array_filter($slots, fn (array $slot): bool => $slot['chargeable']));
        if ($chargeable === []) {
            return;
        }
        $taken = LeaveRequestDay::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('active', true)
            ->where('chargeable', true)
            ->whereIn('leave_date', array_unique(array_column($chargeable, 'leave_date')))
            ->get(['leave_date', 'slot'])
            ->map(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString().'|'.$day->slot)
            ->all();
        $clashes = array_values(array_unique(array_map(fn (array $slot): string => $slot['leave_date'], array_filter($chargeable, fn (array $slot): bool => in_array($slot['leave_date'].'|'.$slot['slot'], $taken, true)))));
        if ($clashes !== []) {
            throw ValidationException::withMessages(['start_date' => 'Leave is already requested or approved on '.implode(', ', $clashes).'.']);
        }
    }

    /**
     * The requested days must fit in the confirmed available balance after the
     * reservations of other pending requests. The request's own reservation is
     * excluded when it is being approved.
     */
    private function assertCovered(LeavePosition $position, string $requested, ?string $excludeRequestId): void
    {
        $row = DB::selectOne(
            "SELECT spare::text AS spare, spare >= ?::numeric AS covered FROM (
                SELECT ?::numeric
                    + coalesce((SELECT sum(CASE WHEN direction = 'credit' THEN amount ELSE -amount END)
                        FROM leave_position_movements WHERE company_id = ? AND leave_position_id = ? AND counts_toward_balance), 0)
                    - coalesce((SELECT sum(requested_days) FROM leave_requests
                        WHERE company_id = ? AND leave_position_id = ? AND state = 'pending' AND id IS DISTINCT FROM ?::text), 0) AS spare
            ) balance",
            [$requested, (string) $position->proposed_amount, $position->company_id, $position->id, $position->company_id, $position->id, $excludeRequestId],
        );
        if (! $row->covered) {
            throw ValidationException::withMessages([
                'start_date' => 'The request needs '.$requested.' days but only '.$row->spare.' confirmed days are available after pending reservations.',
            ]);
        }
    }

    private function assertApprover(LeaveRequest $request, string $actorId, int $level): void
    {
        $refusal = match (true) {
            $request->state !== LeaveRequest::PENDING => 'Only a pending leave request can be approved or rejected.',
            $level > $request->required_levels => 'This request has no further approval step.',
            ! app(LeaveApproverGrant::class)->allows($actorId, $request->company_id, $level) => 'You hold no leave approver grant for level '.$level.' in this company.',
            $actorId === $request->submitted_by_user_id || $actorId === $this->linkedUser($request->company_id, $request->employee_id) => 'An approver cannot act on a request they submitted or their own leave.',
            $level === 2 && LeaveRequestApproval::query()->where('company_id', $request->company_id)->where('leave_request_id', $request->id)->where('approval_level', 1)->value('acted_by_user_id') === $actorId => 'The level-2 approver must differ from the level-1 approver.',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['decision' => $refusal]);
        }
    }

    private function assertNotFinalized(string $companyId, Carbon $from, Carbon $to): void
    {
        $finalized = AttendancePeriod::query()
            ->where('company_id', $companyId)
            ->where('period_state', 'finalized')
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereDate('period_end', '>=', $from->toDateString())
            ->exists();
        if ($finalized) {
            throw ValidationException::withMessages(['start_date' => 'The requested dates are inside a finalized attendance period.']);
        }
    }

    private function lockedRequest(string $companyId, string $requestId): LeaveRequest
    {
        $request = LeaveRequest::query()->where('company_id', $companyId)->whereKey($requestId)->lockForUpdate()->first();
        if (! $request instanceof LeaveRequest) {
            throw ValidationException::withMessages(['request' => 'This leave request does not belong to the active company.']);
        }
        if ($request->state !== LeaveRequest::PENDING) {
            throw ValidationException::withMessages(['request' => 'This leave request is already '.$request->state.'.']);
        }

        return $request;
    }

    private function date(string $value, string $field): Carbon
    {
        $date = Carbon::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([$field => 'The date must be a real calendar date.']);
        }

        return $date;
    }

    private function actorId(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw new \RuntimeException('A leave request action requires the acting user.');
        }

        return $actorId;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>  $new
     */
    private function audit(string $companyId, LeaveRequest $request, string $action, ?array $previous, array $new, string $reason): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, AuditEvent::SUBJECT_LEAVE_REQUEST, (string) $request->id, $action, $previous, $new, $reason);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function guarded(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback) {
                $result = $callback();
                DB::statement('SET CONSTRAINTS leave_requests_effects_check IMMEDIATE');
                DB::statement('SET CONSTRAINTS leave_requests_effects_check DEFERRED');

                return $result instanceof Model ? $result->refresh() : $result;
            });
        } catch (QueryException $exception) {
            $state = $exception->errorInfo[0] ?? null;
            if ($state === '23505' && str_contains((string) ($exception->errorInfo[2] ?? ''), 'leave_cancellation_requests_one_')) {
                throw ValidationException::withMessages(['request' => 'A cancellation request for this leave already exists.']);
            }
            if ($state === '23505') {
                throw ValidationException::withMessages(['start_date' => 'Leave is already requested or approved on one of these dates.']);
            }
            if (in_array($state, ['40001', '40P01'], true)) {
                throw ValidationException::withMessages(['request' => 'Leave changed at the same time. Reload and try again.']);
            }
            if (in_array($state, ['23514', '42501'], true) && preg_match('/ERROR:\s+(.+?)(\n|$)/', (string) ($exception->errorInfo[2] ?? ''), $match)) {
                throw ValidationException::withMessages(['request' => trim($match[1])]);
            }

            throw $exception;
        }
    }
}
