<?php

namespace App\Leave;

use App\Models\Employee;
use App\Models\LeavePosition;
use App\Models\LeaveType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only confirmed balances. Only a confirmed position whose period covers
 * the date counts; proposed and excepted positions never do. The available
 * amount is the confirmed opening plus credits minus debits recorded after
 * confirmation. A negative result is reported as it is, not clamped.
 */
class LeaveBalanceRegistry
{
    /**
     * Every confirmed balance of one employee whose period covers the date.
     *
     * @return list<array<string, mixed>>
     */
    public function confirmedForEmployee(string $companyId, string $employeeId, Carbon $on): array
    {
        if (! Employee::query()->where('company_id', $companyId)->whereKey($employeeId)->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'The employee must belong to the active company.']);
        }
        $types = LeavePosition::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('status', LeavePosition::STATUS_CONFIRMED)
            ->whereDate('period_start', '<=', $on->toDateString())
            ->whereDate('period_end', '>=', $on->toDateString())
            ->with('leaveType')
            ->get();

        return $types
            ->map(fn (LeavePosition $position): array => $this->confirmed($companyId, $employeeId, $position->leave_type_id, $on) + [
                'leave_type_name' => $position->leaveType?->name,
                'leave_type_status' => $position->leaveType?->status,
            ])
            ->sortBy('leave_type_name')
            ->values()
            ->all();
    }

    /**
     * @return array{position_id: string, employee_id: string, leave_type_id: string, period_start: string, period_end: string, opening_amount: string, credits: string, debits: string, available: string, reserved: string, available_to_request: string, confirmed_at: ?string, confirmed_by_user_id: string}|null
     */
    public function confirmed(string $companyId, string $employeeId, string $leaveTypeId, Carbon $on): ?array
    {
        if (! Employee::query()->where('company_id', $companyId)->whereKey($employeeId)->exists()) {
            throw ValidationException::withMessages(['employee_id' => 'The employee must belong to the active company.']);
        }
        if (! LeaveType::query()->where('company_id', $companyId)->whereKey($leaveTypeId)->exists()) {
            throw ValidationException::withMessages(['leave_type_id' => 'The leave type must belong to the active company.']);
        }
        $position = LeavePosition::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('status', LeavePosition::STATUS_CONFIRMED)
            ->whereDate('period_start', '<=', $on->toDateString())
            ->whereDate('period_end', '>=', $on->toDateString())
            ->first();
        if (! $position instanceof LeavePosition) {
            return null;
        }
        $totals = DB::selectOne(
            "WITH ledger AS (
                SELECT
                    coalesce(sum(amount) FILTER (WHERE direction = 'credit'), 0) AS credits,
                    coalesce(sum(amount) FILTER (WHERE direction = 'debit'), 0) AS debits
                FROM leave_position_movements
                WHERE company_id = ? AND leave_position_id = ? AND counts_toward_balance
            ), pending AS (
                SELECT coalesce(sum(requested_days), 0) AS reserved
                FROM leave_requests
                WHERE company_id = ? AND leave_position_id = ? AND state = 'pending'
            )
            SELECT
                ledger.credits::text AS credits,
                ledger.debits::text AS debits,
                (?::numeric + ledger.credits - ledger.debits)::text AS available,
                pending.reserved::text AS reserved,
                (?::numeric + ledger.credits - ledger.debits - pending.reserved)::text AS available_to_request
            FROM ledger, pending",
            [$companyId, $position->id, $companyId, $position->id, (string) $position->proposed_amount, (string) $position->proposed_amount],
        );

        return [
            'position_id' => $position->id,
            'employee_id' => $position->employee_id,
            'leave_type_id' => $position->leave_type_id,
            'period_start' => $position->period_start->toDateString(),
            'period_end' => $position->period_end->toDateString(),
            'opening_amount' => (string) $position->proposed_amount,
            'credits' => $totals->credits,
            'debits' => $totals->debits,
            'available' => $totals->available,
            'reserved' => $totals->reserved,
            'available_to_request' => $totals->available_to_request,
            'confirmed_at' => $position->confirmation_recorded_at?->toIso8601String(),
            'confirmed_by_user_id' => (string) $position->confirmation_actor_id,
        ];
    }
}
