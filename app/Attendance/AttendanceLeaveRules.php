<?php

namespace App\Attendance;

use App\Models\AttendanceLeaveStatusCode;
use App\Models\AttendancePolicy;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\LeaveType;
use App\Models\ShiftVersion;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Approved leave as seen by the day calculation: the active chargeable slots
 * of finally approved leave, the company's status mapping per leave type, and
 * the worked-portion boundaries of a half day.
 */
class AttendanceLeaveRules
{
    /**
     * Two separately approved half-day requests make a combined day: the
     * first-half request is the leave reference and the second-half request is
     * kept beside it.
     *
     * @return array{leave_request_id: string, leave_type_id: string, portion: string, second_half_leave_request_id?: string, second_half_leave_type_id?: string}|null
     */
    public function approvedLeave(string $companyId, string $employeeId, Carbon $date): ?array
    {
        $slots = LeaveRequestDay::query()
            ->join('leave_requests', function ($join): void {
                $join->on('leave_requests.company_id', '=', 'leave_request_days.company_id')
                    ->on('leave_requests.id', '=', 'leave_request_days.leave_request_id');
            })
            ->where('leave_request_days.company_id', $companyId)
            ->where('leave_request_days.employee_id', $employeeId)
            ->whereDate('leave_request_days.leave_date', $date->toDateString())
            ->where('leave_request_days.active', true)
            ->where('leave_request_days.chargeable', true)
            ->where('leave_requests.state', LeaveRequest::APPROVED)
            ->get(['leave_request_days.slot', 'leave_requests.id as request_id', 'leave_requests.leave_type_id']);
        if ($slots->isEmpty()) {
            return null;
        }
        if ($slots->pluck('request_id')->unique()->count() > 1) {
            $first = $slots->firstWhere('slot', 'first_half');
            $second = $slots->firstWhere('slot', 'second_half');

            return [
                'leave_request_id' => (string) $first->request_id,
                'leave_type_id' => (string) $first->leave_type_id,
                'portion' => 'combined',
                'second_half_leave_request_id' => (string) $second->request_id,
                'second_half_leave_type_id' => (string) $second->leave_type_id,
            ];
        }

        return [
            'leave_request_id' => (string) $slots->first()->request_id,
            'leave_type_id' => (string) $slots->first()->leave_type_id,
            'portion' => $slots->count() >= 2 ? 'full' : (string) $slots->first()->slot,
        ];
    }

    public function statusCode(string $companyId, string $leaveTypeId, string $portion): string
    {
        $mapping = AttendanceLeaveStatusCode::query()->where('company_id', $companyId)->where('leave_type_id', $leaveTypeId)->first();
        $code = $portion === 'full' ? $mapping?->full_day_status_code : $mapping?->half_day_status_code;
        if (! is_string($code) || $code === '') {
            $name = LeaveType::query()->where('company_id', $companyId)->whereKey($leaveTypeId)->value('name') ?? $leaveTypeId;
            throw ValidationException::withMessages([
                'leave' => 'Leave type '.$name.' has no '.($portion === 'full' ? 'full-day' : 'half-day').' attendance status code. Map it in Attendance Setup before calculating this day.',
            ]);
        }

        return $code;
    }

    /**
     * The company-wide code for a day made of two separately approved half-day
     * requests, whatever their leave types.
     */
    public function combinedStatusCode(AttendancePolicy $policy): string
    {
        $code = $policy->getAttribute('combined_leave_status_code');
        if (! is_string($code) || trim($code) === '') {
            throw ValidationException::withMessages([
                'leave' => 'Two approved half-day leave requests cover this day and the company has no combined leave status code. Set it in Attendance Setup before calculating this day.',
            ]);
        }

        return $code;
    }

    /**
     * The worked portion of a half day. The split is an offset from the shift
     * start, so it also lands correctly on the next calendar day of an
     * overnight shift. Punches and approved missing-punch times count only on
     * the worked side, plus the shift version's punch margin at the split. The
     * margin reaches at most halfway into the leave portion: a time nearer the
     * far end of the leave portion belongs to the leave, not to the worked half.
     *
     * @return array{start: Carbon, end: Carbon, collect_from: Carbon, collect_to: Carbon}
     */
    public function workedPortion(ShiftVersion $version, Carbon $shiftStart, Carbon $shiftEnd, string $leavePortion): array
    {
        if ($version->half_split_minutes === null) {
            throw ValidationException::withMessages([
                'leave' => 'The shift in force on this day has no half-day split. Add a shift version with the split in Attendance Setup before calculating half-day leave.',
            ]);
        }
        $split = $shiftStart->copy()->addMinutes((int) $version->half_split_minutes);
        if ($leavePortion === 'first_half') {
            $reach = min((int) ($version->punch_before_start_minutes ?? 0), intdiv((int) $version->half_split_minutes, 2));

            return [
                'start' => $split,
                'end' => $shiftEnd->copy(),
                'collect_from' => $split->copy()->subMinutes($reach),
                'collect_to' => $shiftEnd->copy()->addYear(),
            ];
        }
        $leaveMinutes = intdiv($shiftEnd->getTimestamp() - $split->getTimestamp(), 60);
        $reach = min((int) ($version->punch_after_end_minutes ?? 0), intdiv($leaveMinutes, 2));

        return [
            'start' => $shiftStart->copy(),
            'end' => $split,
            'collect_from' => $shiftStart->copy()->subYear(),
            'collect_to' => $split->copy()->addMinutes($reach),
        ];
    }
}
