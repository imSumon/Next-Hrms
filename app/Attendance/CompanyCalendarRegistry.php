<?php

namespace App\Attendance;

use App\Audit\EmployeeAuditTrail;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWeeklyOffAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Company holidays, working-day exceptions and effective-dated weekly-off
 * rules. A working-day exception overrides holidays and weekly offs, never a
 * published roster entry. Changes to finalized periods are refused; changes to
 * calculated open days need confirmation and nothing is recalculated here.
 */
class CompanyCalendarRegistry
{
    public function __construct(private ScheduleChangeGuard $guard) {}

    /**
     * @return array{day_kind: string, name: ?string}
     */
    public function classify(string $companyId, Carbon $date): array
    {
        $cache = AttendanceEvaluationCache::active();

        return $cache === null
            ? $this->classifyUncached($companyId, $date)
            : $cache->remember('calendar|'.$companyId.'|'.$date->toDateString(), fn (): array => $this->classifyUncached($companyId, $date));
    }

    /**
     * @return array{day_kind: string, name: ?string}
     */
    /**
     * GAP-P1-WO-01: the calendar classification for one employee. Precedence:
     * a calendar day (holiday or working-day exception) first, then the
     * employee weekly-off assignment covering the date (weekdays 0 = no weekly
     * off), then the company weekly-off rules as the default. A published
     * roster entry still wins before this, in ScheduleResolver.
     *
     * @return array{day_kind: string, name: ?string, basis: string}
     */
    public function classifyForEmployee(string $companyId, string $employeeId, Carbon $date): array
    {
        $cache = AttendanceEvaluationCache::active();
        $resolve = function () use ($companyId, $employeeId, $date): array {
            $day = AttendanceCalendarDay::query()->where('company_id', $companyId)->whereDate('calendar_date', $date->toDateString())->first();
            if ($day instanceof AttendanceCalendarDay) {
                return $this->classifyUncached($companyId, $date) + ['basis' => 'calendar_day'];
            }
            $assignment = $this->employeeAssignment($companyId, $employeeId, $date);
            if ($assignment instanceof EmployeeWeeklyOffAssignment) {
                return ['day_kind' => $assignment->isOff($date->dayOfWeek) ? 'weekly_off' : 'working', 'name' => null, 'basis' => 'employee_weekly_off'];
            }

            return $this->classifyUncached($companyId, $date) + ['basis' => 'company_weekly_off'];
        };

        return $cache === null
            ? $resolve()
            : $cache->remember('calendar-employee|'.$companyId.'|'.$employeeId.'|'.$date->toDateString(), $resolve);
    }

    public function employeeAssignment(string $companyId, string $employeeId, Carbon $date): ?EmployeeWeeklyOffAssignment
    {
        return EmployeeWeeklyOffAssignment::query()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->first();
    }

    private function classifyUncached(string $companyId, Carbon $date): array
    {
        $day =AttendanceCalendarDay::query()->where('company_id', $companyId)->whereDate('calendar_date', $date->toDateString())->first();
        if ($day instanceof AttendanceCalendarDay) {
            return $day->day_kind === AttendanceCalendarDay::WORKING_DAY
                ? ['day_kind' => 'working', 'name' => $day->name]
                : ['day_kind' => 'holiday', 'name' => $day->name];
        }
        $weeklyOff = AttendanceWeeklyOffRule::query()
            ->where('company_id', $companyId)
            ->where('weekday', $date->dayOfWeek)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->exists();

        return ['day_kind' => $weeklyOff ? 'weekly_off' : 'working', 'name' => null];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $companyId, int $year): array
    {
        $policy = AttendancePolicy::query()->where('company_id', $companyId)->first();

        return [
            'year' => $year,
            'days' => AttendanceCalendarDay::query()
                ->where('company_id', $companyId)
                ->whereBetween('calendar_date', [$year.'-01-01', $year.'-12-31'])
                ->orderBy('calendar_date')
                ->get()
                ->map(fn (AttendanceCalendarDay $day): array => $this->dayRow($day))
                ->values()
                ->all(),
            'weekly_off_rules' => AttendanceWeeklyOffRule::query()
                ->where('company_id', $companyId)
                ->orderBy('weekday')
                ->orderBy('effective_from')
                ->get()
                ->map(fn (AttendanceWeeklyOffRule $rule): array => $this->ruleRow($rule))
                ->values()
                ->all(),
            'status_codes' => [
                'holiday_status_code' => $policy?->holiday_status_code,
                'holiday_attended_status_code' => $policy?->holiday_attended_status_code,
                'non_working_status_code' => $policy?->non_working_status_code,
                'non_working_attended_status_code' => $policy?->non_working_attended_status_code,
            ],
        ];
    }

    /**
     * @return array{day: array<string, mixed>, impact: list<array<string, mixed>>}
     */
    public function saveDay(string $companyId, string $date, string $dayKind, string $name, bool $confirmImpact): array
    {
        $day = Carbon::createFromFormat('!Y-m-d', $date);
        $name = trim($name);

        return $this->transaction(function () use ($companyId, $day, $dayKind, $name, $confirmImpact): array {
            $this->lockCompany($companyId);
            $existing = AttendanceCalendarDay::query()->where('company_id', $companyId)->whereDate('calendar_date', $day->toDateString())->lockForUpdate()->first();
            if ($existing instanceof AttendanceCalendarDay && $existing->day_kind === $dayKind && $existing->name === $name) {
                return ['day' => $this->dayRow($existing), 'impact' => []];
            }
            $this->guard->assertNotFinalized($companyId, $day, $day, 'calendar_date');
            $impact = $this->impact($companyId, fn (Builder $query) => $query->whereDate('work_date', $day->toDateString()));
            $kindChanges = ! $existing instanceof AttendanceCalendarDay || $existing->day_kind !== $dayKind;
            $this->guard->assertConfirmed($kindChanges ? $impact : [], $confirmImpact);

            $previous = $existing instanceof AttendanceCalendarDay ? $this->dayRow($existing) : null;
            $row = $existing ?? new AttendanceCalendarDay(['company_id' => $companyId, 'calendar_date' => $day->toDateString()]);
            $row->day_kind = $dayKind;
            $row->name = $name;
            $row->save();
            $this->audit($companyId, AuditEvent::SUBJECT_CALENDAR_DAY, $row->id, AuditEvent::ACTION_CALENDAR_DAY_SAVED, $previous, $this->dayRow($row));

            return ['day' => $this->dayRow($row), 'impact' => $kindChanges ? $impact : []];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function removeDay(string $companyId, string $dayId, bool $confirmImpact): array
    {
        return $this->transaction(function () use ($companyId, $dayId, $confirmImpact): array {
            $this->lockCompany($companyId);
            $row = AttendanceCalendarDay::query()->where('company_id', $companyId)->where('id', $dayId)->lockForUpdate()->first();
            if (! $row instanceof AttendanceCalendarDay) {
                throw ValidationException::withMessages(['calendar_day' => 'This calendar day does not belong to the active company.']);
            }
            $date = $row->calendar_date->copy();
            $this->guard->assertNotFinalized($companyId, $date, $date, 'calendar_date');
            $impact = $this->impact($companyId, fn (Builder $query) => $query->whereDate('work_date', $date->toDateString()));
            $this->guard->assertConfirmed($impact, $confirmImpact);
            $previous = $this->dayRow($row);
            $row->delete();
            $this->audit($companyId, AuditEvent::SUBJECT_CALENDAR_DAY, $dayId, AuditEvent::ACTION_CALENDAR_DAY_REMOVED, $previous, null);

            return $impact;
        });
    }

    /**
     * @return array{rule: array<string, mixed>, impact: list<array<string, mixed>>}
     */
    public function addRule(string $companyId, int $weekday, string $effectiveFrom, ?string $effectiveTo, bool $confirmImpact): array
    {
        $from = Carbon::createFromFormat('!Y-m-d', $effectiveFrom);
        $to = $effectiveTo === null ? null : Carbon::createFromFormat('!Y-m-d', $effectiveTo);
        if ($to !== null && $to->lessThan($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The rule must end on or after its first day.']);
        }

        return $this->transaction(function () use ($companyId, $weekday, $from, $to, $confirmImpact): array {
            $this->lockCompany($companyId);
            $overlap = AttendanceWeeklyOffRule::query()
                ->where('company_id', $companyId)
                ->where('weekday', $weekday)
                ->whereDate('effective_from', '<=', ($to ?? Carbon::create(9999, 12, 31))->toDateString())
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
                ->first();
            if ($overlap instanceof AttendanceWeeklyOffRule) {
                throw ValidationException::withMessages([
                    'effective_from' => 'This weekday already has a weekly-off rule from '.$overlap->effective_from->toDateString().' to '.($overlap->effective_to?->toDateString() ?? 'open').'.',
                ]);
            }
            $this->guard->assertNotFinalized($companyId, $from, $to);
            $impact = $this->weekdayImpact($companyId, $weekday, $from, $to);
            $this->guard->assertConfirmed($impact, $confirmImpact);
            $rule = AttendanceWeeklyOffRule::query()->create([
                'company_id' => $companyId,
                'weekday' => $weekday,
                'effective_from' => $from->toDateString(),
                'effective_to' => $to?->toDateString(),
            ]);
            $this->audit($companyId, AuditEvent::SUBJECT_WEEKLY_OFF_RULE, $rule->id, AuditEvent::ACTION_WEEKLY_OFF_RULE_ADDED, null, $this->ruleRow($rule));

            return ['rule' => $this->ruleRow($rule), 'impact' => $impact];
        });
    }

    /**
     * @return array{rule: array<string, mixed>, impact: list<array<string, mixed>>}
     */
    public function endRule(string $companyId, string $ruleId, string $effectiveTo, bool $confirmImpact): array
    {
        $newTo = Carbon::createFromFormat('!Y-m-d', $effectiveTo);

        return $this->transaction(function () use ($companyId, $ruleId, $newTo, $confirmImpact): array {
            $this->lockCompany($companyId);
            $rule = $this->rule($companyId, $ruleId);
            if ($newTo->lessThan($rule->effective_from)) {
                throw ValidationException::withMessages(['effective_to' => 'The rule must end on or after its first day. Remove it instead.']);
            }
            if ($rule->effective_to !== null && ! $newTo->lessThan($rule->effective_to)) {
                throw ValidationException::withMessages(['effective_to' => 'A weekly-off rule can only be ended earlier. Add a new rule to extend it.']);
            }
            $affectedFrom = $newTo->copy()->addDay();
            $this->guard->assertNotFinalized($companyId, $affectedFrom, $rule->effective_to, 'effective_to');
            $impact = $this->weekdayImpact($companyId, $rule->weekday, $affectedFrom, $rule->effective_to);
            $this->guard->assertConfirmed($impact, $confirmImpact);
            $previous = $rule->effective_to?->toDateString();
            $rule->effective_to = $newTo->toDateString();
            $rule->save();
            $this->audit($companyId, AuditEvent::SUBJECT_WEEKLY_OFF_RULE, $rule->id, AuditEvent::ACTION_WEEKLY_OFF_RULE_ENDED, ['effective_to' => $previous], ['effective_to' => $newTo->toDateString()]);

            return ['rule' => $this->ruleRow($rule->fresh()), 'impact' => $impact];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function removeRule(string $companyId, string $ruleId, bool $confirmImpact): array
    {
        return $this->transaction(function () use ($companyId, $ruleId, $confirmImpact): array {
            $this->lockCompany($companyId);
            $rule = $this->rule($companyId, $ruleId);
            $this->guard->assertNotFinalized($companyId, $rule->effective_from->copy(), $rule->effective_to?->copy());
            $impact = $this->weekdayImpact($companyId, $rule->weekday, $rule->effective_from->copy(), $rule->effective_to?->copy());
            $this->guard->assertConfirmed($impact, $confirmImpact);
            $previous = $this->ruleRow($rule);
            $rule->delete();
            $this->audit($companyId, AuditEvent::SUBJECT_WEEKLY_OFF_RULE, $ruleId, AuditEvent::ACTION_WEEKLY_OFF_RULE_REMOVED, $previous, null);

            return $impact;
        });
    }

    /**
     * @param  callable(Builder): mixed  $scope
     * @return list<array{employee_id: string, employee_code: ?string, work_date: string, generation_kind: ?string}>
     */
    private function impact(string $companyId, callable $scope): array
    {
        $query = AttendanceDayResult::query()->where('company_id', $companyId);
        $scope($query);
        $results = $query->orderBy('work_date')->orderBy('employee_id')->get();
        $kinds = AttendanceDayResultVersion::query()->whereIn('id', $results->pluck('current_version_id'))->pluck('generation_kind', 'id');
        $codes = Employee::query()->where('company_id', $companyId)->whereIn('id', $results->pluck('employee_id')->unique())->pluck('employee_code', 'id');

        return $results->map(fn (AttendanceDayResult $result): array => [
            'employee_id' => $result->employee_id,
            'employee_code' => $codes[$result->employee_id] ?? null,
            'work_date' => $result->work_date->toDateString(),
            'generation_kind' => $kinds[$result->current_version_id] ?? null,
        ])->values()->all();
    }

    /**
     * @return list<array{employee_id: string, employee_code: ?string, work_date: string, generation_kind: ?string}>
     */
    private function weekdayImpact(string $companyId, int $weekday, Carbon $from, ?Carbon $to): array
    {
        return $this->impact($companyId, fn (Builder $query) => $query
            ->whereDate('work_date', '>=', $from->toDateString())
            ->when($to !== null, fn ($inner) => $inner->whereDate('work_date', '<=', $to->toDateString()))
            ->whereRaw('extract(dow from work_date) = ?', [$weekday]));
    }

    private function rule(string $companyId, string $ruleId): AttendanceWeeklyOffRule
    {
        $rule = AttendanceWeeklyOffRule::query()->where('company_id', $companyId)->where('id', $ruleId)->lockForUpdate()->first();
        if (! $rule instanceof AttendanceWeeklyOffRule) {
            throw ValidationException::withMessages(['rule' => 'This weekly-off rule does not belong to the active company.']);
        }

        return $rule;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function transaction(callable $callback): mixed
    {
        try {
            return DB::transaction(function () use ($callback) {
                DB::statement("SET LOCAL TIME ZONE 'UTC'");

                return $callback();
            });
        } catch (QueryException $exception) {
            $state = $exception->errorInfo[0] ?? null;
            if (in_array($state, ['23505', '23P01', '40001', '40P01'], true)) {
                throw ValidationException::withMessages([
                    'calendar' => $state === '23P01'
                        ? 'Weekly-off rules for the same weekday cannot overlap.'
                        : 'The company calendar changed at the same time. Reload and try again.',
                ]);
            }

            throw $exception;
        }
    }

    private function lockCompany(string $companyId): void
    {
        if (! Company::query()->whereKey($companyId)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['company_id' => 'The active company does not exist.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function dayRow(AttendanceCalendarDay $day): array
    {
        return ['id' => $day->id, 'calendar_date' => $day->calendar_date->toDateString(), 'day_kind' => $day->day_kind, 'name' => $day->name];
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleRow(AttendanceWeeklyOffRule $rule): array
    {
        return [
            'id' => $rule->id,
            'weekday' => $rule->weekday,
            'effective_from' => $rule->effective_from->toDateString(),
            'effective_to' => $rule->effective_to?->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function audit(string $companyId, string $subjectKind, string $subjectId, string $action, ?array $previous, ?array $new): void
    {
        app(EmployeeAuditTrail::class)->record($companyId, $subjectKind, $subjectId, $action, $previous, $new);
    }
}
