<?php

namespace App\Attendance;

use App\Models\Employee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shared validation for company-scoped attendance batch selections.
 */
class AttendanceSelection
{
    public const MAX_RANGE_DAYS = 31;

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(string $from, string $to): array
    {
        $first = Carbon::createFromFormat('!Y-m-d', $from);
        $last = Carbon::createFromFormat('!Y-m-d', $to);
        if ($first === false || $last === false || $first->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
            throw ValidationException::withMessages(['from' => 'The dates must be real calendar dates.']);
        }
        if ($last->lessThan($first)) {
            throw ValidationException::withMessages(['to' => 'The range must end on or after its first day.']);
        }
        if ($first->diffInDays($last) + 1 > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Select at most '.self::MAX_RANGE_DAYS.' days.']);
        }

        return [$first, $last];
    }

    /**
     * @param  list<string>|null  $employeeIds
     * @return list<string>|null
     */
    public function employees(string $companyId, ?array $employeeIds): ?array
    {
        if ($employeeIds === null || $employeeIds === []) {
            return null;
        }
        $employeeIds = array_values(array_unique($employeeIds));
        sort($employeeIds);
        $found = Employee::query()->where('company_id', $companyId)->whereIn('id', $employeeIds)->count();
        if ($found !== count($employeeIds)) {
            throw ValidationException::withMessages(['employee_ids' => 'Every selected employee must belong to the active company.']);
        }

        return $employeeIds;
    }

    /**
     * @return list<string>
     */
    public function messages(ValidationException $exception): array
    {
        return array_values(Collection::make($exception->errors())->flatten()->all());
    }
}
