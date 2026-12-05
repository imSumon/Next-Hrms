<?php

namespace Tests\Feature;

use App\Leave\LeavePositionRegistry;
use App\Models\AttendanceCalendarDay;
use App\Models\AttendanceLeaveStatusCode;
use App\Models\AttendancePolicy;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\LeaveApprovalSetting;
use App\Models\LeaveApprover;
use App\Models\LeaveBalanceConfirmer;
use App\Models\LeavePosition;
use App\Models\LeavePositionWriter;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Synthetic leave fixtures: 2026-09-04 is a Friday weekly off and 2026-09-02
 * a company holiday; the employee holds a confirmed 2026 balance.
 */
trait LeaveFixtures
{
    /**
     * The shift defaults to 09:00-18:00 with a 240-minute half-day split, and the
     * leave type maps to LV (full day) and HLV (half day).
     *
     * @param  array{start?: string, end?: string, crosses_midnight?: bool, split?: ?int, before?: int, after?: int, mapping?: bool, half_code?: ?string, policy?: array<string, mixed>}  $options
     * @return array{company: Company, writer: User, employee_user: User, approver1: User, approver2: User, employee: Employee, type: LeaveType, position: LeavePosition, shift: Shift, confirmer: User}
     */
    protected function fixture(string $name, string $amount = '10', int $levels = 1, array $options = []): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $writer = $this->member($company);
        LeavePositionWriter::query()->insert(['company_id' => $company->id, 'user_id' => $writer->id, 'authorized_at' => now()]);
        $confirmer = $this->member($company);
        LeaveBalanceConfirmer::query()->insert(['company_id' => $company->id, 'user_id' => $confirmer->id, 'authorized_at' => now()]);
        $employee = $this->employee($company, 'LR-1');
        $employeeUser = $this->member($company);
        CompanyMembership::query()->where('user_id', $employeeUser->id)->where('company_id', $company->id)->update(['employee_id' => $employee->id]);
        $approver1 = $this->member($company);
        $approver2 = $this->member($company);
        LeaveApprover::query()->insert([
            ['company_id' => $company->id, 'user_id' => $approver1->id, 'approval_level' => 1, 'authorized_at' => now()],
            ['company_id' => $company->id, 'user_id' => $approver2->id, 'approval_level' => 2, 'authorized_at' => now()],
        ]);
        LeaveApprovalSetting::query()->create(['company_id' => $company->id, 'approval_levels' => $levels]);
        AttendancePolicy::query()->create(($options['policy'] ?? []) + ['company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last', 'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'correction_fields' => '']);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'Synthetic General']);
        ShiftVersion::query()->create([
            'company_id' => $company->id,
            'shift_id' => $shift->id,
            'start_time' => $options['start'] ?? '09:00',
            'end_time' => $options['end'] ?? '18:00',
            'crosses_midnight' => $options['crosses_midnight'] ?? false,
            'effective_from' => '2026-01-01',
            'half_split_minutes' => array_key_exists('split', $options) ? $options['split'] : 240,
            'punch_before_start_minutes' => $options['before'] ?? null,
            'punch_after_end_minutes' => $options['after'] ?? null,
        ]);
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
        AttendanceWeeklyOffRule::query()->create(['company_id' => $company->id, 'weekday' => 5, 'effective_from' => '2026-01-01']);
        AttendanceCalendarDay::query()->create(['company_id' => $company->id, 'calendar_date' => '2026-09-02', 'day_kind' => 'holiday', 'name' => 'Synthetic holiday']);
        $type = LeaveType::query()->create(['company_id' => $company->id, 'name' => 'Synthetic Annual', 'status' => 'Active']);
        if ($options['mapping'] ?? true) {
            AttendanceLeaveStatusCode::query()->create(['company_id' => $company->id, 'leave_type_id' => $type->id, 'full_day_status_code' => 'LV', 'half_day_status_code' => array_key_exists('half_code', $options) ? $options['half_code'] : 'HLV']);
        }
        $position = LeavePosition::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'proposed_amount' => $amount, 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'source_evidence' => 'Synthetic evidence', 'stated_basis' => 'Synthetic basis', 'status' => 'proposed', 'recorded_by_user_id' => $writer->id]);
        $this->actAs($confirmer, $company);
        app(LeavePositionRegistry::class)->confirm($position, 'Synthetic confirmation');

        return ['company' => $company, 'writer' => $writer, 'employee_user' => $employeeUser, 'approver1' => $approver1, 'approver2' => $approver2, 'employee' => $employee, 'type' => $type, 'position' => $position->fresh(), 'shift' => $shift, 'confirmer' => $confirmer];
    }

    protected function member(Company $company): User
    {
        return $this->signInFor($company, false);
    }

    protected function actAs(User $user, Company $company): void
    {
        $this->actingAs($user);
        $this->withSession([CompanyContext::SESSION_KEY => $company->id]);
    }

    protected function employee(Company $company, string $code): Employee
    {
        $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]);

        return $this->syntheticEmploymentEpisodes() ? $this->employedSince($employee) : $employee;
    }

    /**
     * ATT-FIX-01B2: fixture employees get a synthetic Open employment episode, because
     * attendance refuses an employee with no employment record. A test class that records
     * its own episodes (salary tests) returns false.
     */
    protected function syntheticEmploymentEpisodes(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, string>  $overrides
     */
    protected function submit(array $fixture, array $overrides): TestResponse
    {
        return $this->postJson('/api/leave-requests', $overrides + [
            'leave_type_id' => $fixture['type']->id,
            'day_portion' => 'full',
            'reason' => 'Synthetic leave',
        ]);
    }

    protected function decide(string $requestId, string $decision): TestResponse
    {
        return $this->postJson('/api/leave-requests/'.$requestId.'/decision', ['decision' => $decision, 'note' => 'Synthetic '.$decision]);
    }

    protected function assertRefused(callable $statement, string $sqlState): void
    {
        try {
            DB::transaction($statement);
            $this->fail('The database accepted a refused change.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0]);
        }
    }
}
