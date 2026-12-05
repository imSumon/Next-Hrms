<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrectionRegistry;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDayResult;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-FIX-01C (H9): a punch-recording writer submits a status correction; only a holder of
 * decide_attendance_correction decides it, never the requester, only inside their company.
 */
class AttendanceCorrectionDecisionTest extends EmployeeDatabaseTestCase
{
    public function test_a_writer_submits_but_cannot_decide_without_the_decision_grant(): void
    {
        $f = $this->fixture('Synthetic Correction Writer');
        $id = $this->submit($f['employee'], 'SL')->assertCreated()->json('id');

        $this->getJson('/api/attendance/corrections')->assertForbidden()->assertJsonPath('action', AttendancePayrollActionGrant::DECIDE_ATTENDANCE_CORRECTION);
        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'approved'])->assertForbidden();
        $this->assertSame('submitted', AttendanceCorrection::query()->find($id)->correction_state);

        // The service refuses too, whatever the route.
        $this->expectException(AuthorizationException::class);
        app(AttendanceCorrectionRegistry::class)->decide($f['company']->id, $id, 'approved');
    }

    public function test_an_independent_decider_without_writer_access_lists_approves_and_rejects(): void
    {
        $f = $this->fixture('Synthetic Correction Independent');
        $approveId = $this->submit($f['employee'], 'SL')->assertCreated()->json('id');
        $rejectId = $this->submit($f['other'], 'SL')->assertCreated()->json('id');
        $decider = $this->decider($f['company']);

        $list = $this->getJson('/api/attendance/corrections')->assertOk();
        $this->assertSame([$approveId, $rejectId], array_column($list->json('data'), 'id'));
        $list->assertJsonPath('data.0.employee_code', 'SYN-COR-1')
            ->assertJsonPath('data.0.original_status_code', 'A')
            ->assertJsonPath('data.0.requested_status_code', 'SL')
            ->assertJsonPath('data.0.can_decide', true);
        // Deciding gives no writer access: the decider cannot submit or calculate.
        $this->submit($f['employee'], 'P')->assertForbidden();
        $this->postJson('/api/attendance/day-results', ['employee_id' => $f['employee']->id, 'work_date' => '2026-09-02'])->assertForbidden();

        $this->postJson('/api/attendance/corrections/'.$approveId.'/decision', ['decision' => 'approved'])->assertOk()->assertJsonPath('correction_state', 'applied');
        $this->postJson('/api/attendance/corrections/'.$rejectId.'/decision', ['decision' => 'rejected'])->assertOk()->assertJsonPath('correction_state', 'rejected');

        $current = AttendanceDayResultVersion::query()->find(AttendanceDayResult::query()->where('employee_id', $f['employee']->id)->value('current_version_id'));
        $this->assertSame(['SL', 'correction'], [$current->status_code, $current->generation_kind]);
        $rejected = AttendanceDayResultVersion::query()->find(AttendanceDayResult::query()->where('employee_id', $f['other']->id)->value('current_version_id'));
        $this->assertSame(['A', 'calculated'], [$rejected->status_code, $rejected->generation_kind]);
        $this->assertSame([$decider->id, $decider->id], [AttendanceCorrection::query()->find($approveId)->decided_by_user_id, AttendanceCorrection::query()->find($rejectId)->decided_by_user_id]);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $approveId)->where('action_kind', 'attendance_correction_applied')->where('acting_user_id', $decider->id)->count());
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $rejectId)->where('action_kind', 'attendance_correction_rejected')->where('acting_user_id', $decider->id)->count());
        $this->getJson('/api/attendance/corrections')->assertOk()->assertJsonPath('data', []);
    }

    public function test_a_requester_holding_both_permissions_cannot_decide_their_own_correction(): void
    {
        $f = $this->fixture('Synthetic Correction Self');
        $this->grantCorrectionDecision($f['company'], $f['operator']);
        $id = $this->submit($f['employee'], 'SL')->assertCreated()->json('id');

        $this->getJson('/api/attendance/corrections')->assertOk()->assertJsonPath('data.0.can_decide', false);
        foreach (['approved', 'rejected'] as $decision) {
            $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => $decision])
                ->assertUnprocessable()->assertJsonPath('errors.correction_id.0', 'The requester cannot decide their own correction.');
        }
        $this->assertSame('submitted', AttendanceCorrection::query()->find($id)->correction_state);
        $this->assertSame(2, AuditEvent::query()->where('subject_id', $id)->where('action_kind', 'attendance_correction_self_review_refused')->count());
    }

    public function test_a_decider_of_another_company_cannot_see_or_decide_the_correction(): void
    {
        $north = $this->fixture('Synthetic Correction North');
        $id = $this->submit($north['employee'], 'SL')->assertCreated()->json('id');
        $south = $this->fixture('Synthetic Correction South');
        $this->decider($south['company']);

        $this->getJson('/api/attendance/corrections')->assertOk()->assertJsonPath('data', []);
        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'approved'])
            ->assertUnprocessable()->assertJsonPath('errors.correction_id.0', 'There is no submitted correction to decide.');
        // A north grant does not help while the south company is active, and the service checks the company too.
        $this->assertFalse(app(\App\Attendance\AttendancePayrollActionGrantCheck::class)->allows((string) auth()->id(), $north['company']->id, AttendancePayrollActionGrant::DECIDE_ATTENDANCE_CORRECTION));
        $this->assertSame('submitted', AttendanceCorrection::query()->find($id)->correction_state);
    }

    public function test_a_finalized_period_refuses_the_decision(): void
    {
        $f = $this->fixture('Synthetic Correction Finalized');
        $id = $this->submit($f['employee'], 'SL')->assertCreated()->json('id');
        AttendancePeriod::query()->create(['company_id' => $f['company']->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'period_state' => 'finalized', 'finalized_by_user_id' => $f['operator']->id, 'finalized_at' => now()]);
        $this->decider($f['company']);

        $this->postJson('/api/attendance/corrections/'.$id.'/decision', ['decision' => 'approved'])->assertUnprocessable();
        $this->assertSame('submitted', AttendanceCorrection::query()->find($id)->correction_state);
    }

    public function test_the_migration_only_appends_the_key_and_keeps_every_grant(): void
    {
        $definition = fn (): string => (string) DB::selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'attendance_payroll_action_grants_action_chk'")->def;
        $grants = fn (): array => DB::table('attendance_payroll_action_grants')->select('action_key', DB::raw('count(*) as n'))->groupBy('action_key')->orderBy('action_key')->pluck('n', 'action_key')->all();
        foreach (AttendancePayrollActionGrant::ACTIONS as $key) {
            $this->assertStringContainsString("'".$key."'", $definition());
        }
        $before = $grants();

        // Rehearsal inside this test's transaction (PostgreSQL DDL is transactional; rolled back afterwards).
        $migration = require base_path('database/migrations/2026_11_30_090000_add_decide_attendance_correction_action_grant.php');
        $migration->down();
        $this->assertStringNotContainsString('decide_attendance_correction', $definition());
        $this->assertStringContainsString("'manage_payroll_policy'", $definition());
        $migration->up();
        $this->assertStringContainsString("'decide_attendance_correction'", $definition());
        $this->assertSame($before, $grants());

        // down() never deletes a grant: it refuses while the key is in use.
        $f = $this->fixture('Synthetic Correction Migration');
        $this->decider($f['company']);
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    /**
     * @return array{company: Company, operator: User, employee: Employee, other: Employee}
     */
    private function fixture(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $operator = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePolicy::query()->create([
            'company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last',
            'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'present_status_code' => 'P', 'incomplete_status_code' => 'A',
            'non_working_status_code' => 'O', 'correction_fields' => 'status_code',
        ]);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '18:00', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
        $employees = [];
        foreach (['SYN-COR-1', 'SYN-COR-2'] as $code) {
            $employee = $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]));
            ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shift->id, 'candidate_kind' => 'default']);
            $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-02'])->assertCreated();
            $employees[] = $employee;
        }

        return ['company' => $company, 'operator' => $operator, 'employee' => $employees[0], 'other' => $employees[1]];
    }

    private function decider(Company $company): User
    {
        $decider = $this->signInFor($company, false);
        $this->grantCorrectionDecision($company, $decider);

        return $decider;
    }

    private function submit(Employee $employee, string $status): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/corrections', ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'status_code' => $status, 'reason' => 'Synthetic correction']);
    }
}
