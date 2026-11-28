<?php

namespace App\Leave;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\LeavePosition;
use App\Models\LeavePositionMovement;
use App\Models\LeaveType;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeavePositionRegistry
{
    /**
     * @return Collection<int, LeavePosition>
     */
    public function list(string $companyId): Collection
    {
        return LeavePosition::query()
            ->where('company_id', $companyId)
            ->with(['employee', 'leaveType'])
            ->orderBy('id')
            ->get();
    }

    public function find(string $companyId, string $positionId): ?LeavePosition
    {
        return LeavePosition::query()
            ->where('company_id', $companyId)
            ->where('id', $positionId)
            ->first();
    }

    /**
     * @param  array{
     *     employee_id: string,
     *     leave_type_id: string,
     *     proposed_amount: string,
     *     period_label: ?string,
     *     period_start: ?string,
     *     period_end: ?string,
     *     source_evidence: string,
     *     stated_basis: string,
     *     status: string
     * }  $attributes
     */
    public function create(string $companyId, array $attributes): LeavePosition
    {
        $this->assertEmployee($companyId, $attributes['employee_id']);
        $this->assertLeaveType($companyId, $attributes['leave_type_id']);
        $actorId = $this->requireActor();

        try {
            return DB::transaction(function () use ($companyId, $attributes, $actorId) {
                $position = LeavePosition::query()->create([
                    'company_id' => $companyId,
                    'recorded_by_user_id' => $actorId,
                    'employee_id' => $attributes['employee_id'],
                    'leave_type_id' => $attributes['leave_type_id'],
                    'proposed_amount' => $attributes['proposed_amount'],
                    'period_label' => $attributes['period_label'],
                    'period_start' => $attributes['period_start'],
                    'period_end' => $attributes['period_end'],
                    'source_evidence' => $attributes['source_evidence'],
                    'stated_basis' => $attributes['stated_basis'],
                    'status' => $attributes['status'],
                ]);

                app(EmployeeAuditTrail::class)->record(
                    $companyId,
                    AuditEvent::SUBJECT_LEAVE_POSITION,
                    (string) $position->id,
                    AuditEvent::ACTION_LEAVE_POSITION_CREATED,
                    null,
                    $this->snapshot($position),
                );

                return $position;
            });
        } catch (QueryException $exception) {
            $this->rethrowUnique($exception);
        }
    }

    /**
     * @param  array{
     *     proposed_amount: string,
     *     period_label: ?string,
     *     period_start: ?string,
     *     period_end: ?string,
     *     source_evidence: string,
     *     stated_basis: string,
     *     status: string
     * }  $attributes
     */
    public function update(LeavePosition $position, array $attributes): LeavePosition
    {
        $actorId = $this->requireActor();
        if ($position->isConfirmed()) {
            throw ValidationException::withMessages([
                'status' => 'A confirmed leave position cannot be changed. Record an adjustment movement instead.',
            ]);
        }
        $previous = $this->snapshot($position);

        return DB::transaction(function () use ($position, $attributes, $previous, $actorId) {
            try {
                $position->fill([
                    'proposed_amount' => $attributes['proposed_amount'],
                    'period_label' => $attributes['period_label'],
                    'period_start' => $attributes['period_start'],
                    'period_end' => $attributes['period_end'],
                    'source_evidence' => $attributes['source_evidence'],
                    'stated_basis' => $attributes['stated_basis'],
                    'status' => $attributes['status'],
                ]);
                if ($position->isDirty()) {
                    $position->last_edited_by_user_id = $actorId;
                }
                $position->save();
            } catch (QueryException $exception) {
                $this->rethrowUnique($exception);
            }

            $next = $this->snapshot($position);
            if ($previous !== $next) {
                app(EmployeeAuditTrail::class)->record(
                    (string) $position->company_id,
                    AuditEvent::SUBJECT_LEAVE_POSITION,
                    (string) $position->id,
                    AuditEvent::ACTION_LEAVE_POSITION_UPDATED,
                    $previous,
                    $next,
                );
            }

            return $position->refresh();
        });
    }

    /**
     * Movements are append-only. On a confirmed position a movement is a
     * positive credit or debit with a reason and counts toward the confirmed
     * balance; earlier movements stay as evidence only.
     *
     * @param  array{
     *     amount: string,
     *     direction: string,
     *     related_reference: ?string,
     *     reverses_movement_id: ?string,
     *     reason?: ?string
     * }  $attributes
     */
    public function recordMovement(LeavePosition $position, array $attributes): LeavePositionMovement
    {
        $actorId = $this->requireActor();
        $reason = isset($attributes['reason']) && trim((string) $attributes['reason']) !== '' ? trim((string) $attributes['reason']) : null;
        $confirmed = $position->fresh()?->isConfirmed() ?? false;
        if ($confirmed) {
            $this->assertConfirmedMovement($attributes, $reason);
        }

        if ($attributes['reverses_movement_id'] !== null) {
            $original = LeavePositionMovement::query()
                ->where('company_id', $position->company_id)
                ->where('leave_position_id', $position->id)
                ->where('id', $attributes['reverses_movement_id'])
                ->first();
            if ($original === null) {
                throw ValidationException::withMessages([
                    'reverses_movement_id' => 'The reversed movement must belong to this position.',
                ]);
            }
            $this->assertReversal($original, $attributes, $confirmed);
        }

        try {
            return DB::transaction(function () use ($position, $attributes, $actorId, $reason) {
                $movement = LeavePositionMovement::query()->create([
                    'company_id' => $position->company_id,
                    'leave_position_id' => $position->id,
                    'amount' => $attributes['amount'],
                    'direction' => $attributes['direction'],
                    'related_reference' => $attributes['related_reference'],
                    'reverses_movement_id' => $attributes['reverses_movement_id'],
                    'reason' => $reason,
                    'acting_user_id' => $actorId,
                    'recorded_at' => now(),
                ])->refresh();

                app(EmployeeAuditTrail::class)->record(
                    (string) $position->company_id,
                    AuditEvent::SUBJECT_LEAVE_POSITION_MOVEMENT,
                    (string) $movement->id,
                    AuditEvent::ACTION_LEAVE_MOVEMENT_RECORDED,
                    null,
                    [
                        'leave_position_id' => $position->id,
                        'amount' => $attributes['amount'],
                        'direction' => $attributes['direction'],
                        'reverses_movement_id' => $attributes['reverses_movement_id'],
                        'counts_toward_balance' => $movement->counts_toward_balance,
                    ],
                    $reason,
                );

                return $movement;
            });
        } catch (QueryException $exception) {
            $this->rethrowRule($exception, 'reverses_movement_id');
        }
    }

    /**
     * Confirm a proposed position. The confirmer must hold the company's
     * confirmer grant and differ from the recorder and the last material editor.
     */
    public function confirm(LeavePosition $position, string $note): LeavePosition
    {
        $actorId = $this->requireActor();
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'A confirmation needs a note.']);
        }

        try {
            return DB::transaction(function () use ($position, $note, $actorId): LeavePosition {
                $locked = LeavePosition::query()
                    ->where('company_id', $position->company_id)
                    ->where('id', $position->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->assertConfirmable($locked, $actorId);
                $previous = $this->snapshot($locked);
                $locked->forceFill([
                    'status' => LeavePosition::STATUS_CONFIRMED,
                    'confirmation_recorded_at' => now(),
                    'confirmation_actor_id' => $actorId,
                    'confirmation_decision' => 'confirmed',
                    'confirmation_note' => $note,
                ])->save();

                app(EmployeeAuditTrail::class)->record(
                    (string) $locked->company_id,
                    AuditEvent::SUBJECT_LEAVE_POSITION,
                    (string) $locked->id,
                    AuditEvent::ACTION_LEAVE_POSITION_CONFIRMED,
                    $previous,
                    $this->snapshot($locked) + [
                        'confirmation_actor_id' => $actorId,
                        'confirmation_recorded_at' => $locked->confirmation_recorded_at?->toIso8601String(),
                        'recorded_by_user_id' => $locked->recorded_by_user_id,
                        'last_edited_by_user_id' => $locked->last_edited_by_user_id,
                    ],
                    $note,
                );

                return $locked->refresh();
            });
        } catch (QueryException $exception) {
            $this->rethrowRule($exception, 'status');
        }
    }

    private function assertConfirmable(LeavePosition $position, string $actorId): void
    {
        $refusal = match (true) {
            $position->isConfirmed() => 'This leave position is already confirmed.',
            $position->status !== 'proposed' => 'Only a proposed leave position can be confirmed.',
            $position->period_start === null || $position->period_end === null => 'Record explicit period start and end dates before confirmation.',
            $position->period_end->lessThan($position->period_start) => 'The period must end on or after it starts.',
            $position->recorded_by_user_id === null => 'The recorder of this position is unknown, so maker-checker separation cannot be verified.',
            $actorId === $position->recorded_by_user_id || $actorId === $position->last_edited_by_user_id => 'The confirmer must differ from the user who recorded or last changed this position.',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['status' => $refusal]);
        }
        $overlap = LeavePosition::query()
            ->where('company_id', $position->company_id)
            ->where('employee_id', $position->employee_id)
            ->where('leave_type_id', $position->leave_type_id)
            ->where('status', LeavePosition::STATUS_CONFIRMED)
            ->whereKeyNot($position->id)
            ->whereDate('period_start', '<=', $position->period_end->toDateString())
            ->whereDate('period_end', '>=', $position->period_start->toDateString())
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages([
                'period_start' => 'A confirmed position for this employee and leave type already covers part of this period.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertConfirmedMovement(array $attributes, ?string $reason): void
    {
        if (! in_array($attributes['direction'], ['credit', 'debit'], true)) {
            throw ValidationException::withMessages(['direction' => 'A movement on a confirmed position is a credit or a debit.']);
        }
        if (! is_numeric($attributes['amount']) || (float) $attributes['amount'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'A movement on a confirmed position needs a positive amount.']);
        }
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => 'A movement on a confirmed position needs a reason.']);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertReversal(LeavePositionMovement $original, array $attributes, bool $confirmed): void
    {
        $refusal = match (true) {
            $original->reverses_movement_id !== null => 'A reversal cannot itself be reversed.',
            LeavePositionMovement::query()->where('company_id', $original->company_id)->where('reverses_movement_id', $original->id)->exists() => 'This movement has already been reversed.',
            $original->counts_toward_balance !== $confirmed => 'A movement recorded before confirmation cannot be reversed after confirmation. Record an adjustment instead.',
            in_array($original->direction, ['credit', 'debit'], true) && $attributes['direction'] !== ($original->direction === 'credit' ? 'debit' : 'credit') => 'A reversal must have the opposite direction of the reversed movement.',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['reverses_movement_id' => $refusal]);
        }
    }

    private function rethrowRule(QueryException $exception, string $field): never
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $messages = [
            '23505' => 'This movement has already been reversed.',
            '23P01' => 'A confirmed position for this employee and leave type already covers part of this period.',
            '42501' => 'Leave balance confirmation is not authorized.',
        ];
        if (isset($messages[$sqlState])) {
            throw ValidationException::withMessages([$field => $messages[$sqlState]]);
        }
        if ($sqlState === '23514' && preg_match('/ERROR:\s+(.+?)(\n|$)/', (string) ($exception->errorInfo[2] ?? ''), $match)) {
            throw ValidationException::withMessages([$field => trim($match[1])]);
        }

        throw $exception;
    }

    /**
     * @return Collection<int, LeavePositionMovement>
     */
    public function movements(LeavePosition $position): Collection
    {
        return LeavePositionMovement::query()
            ->where('company_id', $position->company_id)
            ->where('leave_position_id', $position->id)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();
    }

    private function requireActor(): string
    {
        $actorId = Auth::id();
        if (! is_string($actorId) || $actorId === '') {
            throw new \RuntimeException('A leave-position record requires the acting user.');
        }

        return $actorId;
    }

    private function assertEmployee(string $companyId, string $employeeId): void
    {
        $exists = Employee::query()
            ->where('company_id', $companyId)
            ->where('id', $employeeId)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'employee_id' => 'The employee must belong to the active company.',
            ]);
        }
    }

    private function assertLeaveType(string $companyId, string $typeId): void
    {
        $exists = LeaveType::query()
            ->where('company_id', $companyId)
            ->where('id', $typeId)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'leave_type_id' => 'The leave type must belong to the active company.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(LeavePosition $position): array
    {
        return [
            'proposed_amount' => (string) $position->proposed_amount,
            'period_label' => $position->period_label,
            'period_start' => $position->period_start?->toDateString(),
            'period_end' => $position->period_end?->toDateString(),
            'source_evidence' => $position->source_evidence,
            'stated_basis' => $position->stated_basis,
            'status' => $position->status,
        ];
    }

    private function rethrowUnique(QueryException $exception): never
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
        if ($sqlState === '23505') {
            throw ValidationException::withMessages([
                'employee_id' => 'A proposed position already exists for this employee, leave type, and period evidence.',
            ]);
        }

        throw $exception;
    }
}
