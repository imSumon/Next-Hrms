<?php

namespace Tests\Feature;

use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\LeaveApprovalSetting;
use App\Models\LeaveApprover;
use App\Models\LeaveBalanceConfirmer;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\LeaveRequestSubmitter;
use App\Models\LeaveType;
use App\Models\ShiftAssignmentCandidate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Tests\EmployeeDatabaseTestCase;

/**
 * LEAVE-CORE-02 on synthetic data. 2026-09-04 is a Friday weekly off and
 * 2026-09-02 a company holiday in every fixture company.
 */
class LeaveRequestTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    public function test_a_full_day_request_reserves_only_chargeable_days(): void
    {
        $f = $this->fixture('Synthetic Leave Reserve');
        $this->actAs($f['employee_user'], $f['company']);

        $this->submit($f, ['start_date' => '2026-09-01', 'end_date' => '2026-09-04', 'requested_days' => '4'])->assertUnprocessable()->assertJsonValidationErrors(['requested_days']);
        $request = $this->submit($f, ['start_date' => '2026-09-01', 'end_date' => '2026-09-04'])
            ->assertCreated()
            ->assertJsonPath('state', 'pending')
            ->assertJsonPath('requested_days', '2.0')
            ->assertJsonPath('submission_channel', 'self')
            ->assertJsonPath('submitted_by_user_id', $f['employee_user']->id)
            ->assertJsonPath('employee_id', $f['employee']->id);

        $days = collect($request->json('days'))->groupBy('leave_date')->map(fn ($slots) => [$slots[0]['day_kind'], $slots->sum(fn ($slot) => (float) $slot['amount'])])->all();
        $this->assertSame(['2026-09-01' => ['working', 1.0], '2026-09-02' => ['holiday', 0.0], '2026-09-03' => ['working', 1.0], '2026-09-04' => ['weekly_off', 0.0]], $days);
        $balance = $this->getJson('/api/my-leave-balance?leave_type_id='.$f['type']->id.'&on=2026-09-01')->assertOk()->json('balance');
        $this->assertSame([10.0, 2.0, 8.0], [(float) $balance['available'], (float) $balance['reserved'], (float) $balance['available_to_request']]);
        $this->assertSame(0, LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count());
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $request->json('id'))->where('action_kind', AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTED)->count());
        $this->assertSame([$request->json('id')], collect($this->getJson('/api/my-leave-requests')->assertOk()->json('data'))->pluck('id')->all());
    }

    public function test_half_days_and_overlap_follow_the_chargeable_slots(): void
    {
        $f = $this->fixture('Synthetic Leave Slots');
        $this->actAs($f['employee_user'], $f['company']);

        $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07', 'day_portion' => 'first_half'])->assertCreated()->assertJsonPath('requested_days', '0.5')->assertJsonCount(1, 'days');
        $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07', 'day_portion' => 'second_half'])->assertCreated();
        $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'Leave is already requested or approved on 2026-09-07.');
        $this->submit($f, ['start_date' => '2026-09-08', 'end_date' => '2026-09-09', 'day_portion' => 'first_half'])->assertUnprocessable()->assertJsonValidationErrors(['day_portion']);
        $this->submit($f, ['start_date' => '2026-09-04', 'end_date' => '2026-09-04', 'day_portion' => 'first_half'])->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'The selected dates contain no chargeable working day.');
        $this->submit($f, ['start_date' => '2026-09-02', 'end_date' => '2026-09-02'])->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'The selected dates contain no chargeable working day.');

        $this->submit($f, ['start_date' => '2026-09-03', 'end_date' => '2026-09-04'])->assertCreated()->assertJsonPath('requested_days', '1.0');
        $this->submit($f, ['start_date' => '2026-09-04', 'end_date' => '2026-09-05'])->assertCreated()->assertJsonPath('requested_days', '1.0');
        $this->submit($f, ['start_date' => '2026-09-05', 'end_date' => '2026-09-05'])->assertUnprocessable()->assertJsonValidationErrors(['start_date']);
        $this->assertSame(4, LeaveRequestDay::query()->where('employee_id', $f['employee']->id)->whereDate('leave_date', '2026-09-04')->where('active', true)->count());

        $this->assertRefused(fn () => LeaveRequestDay::query()->where('employee_id', $f['employee']->id)->whereDate('leave_date', '2026-09-05')->where('slot', 'first_half')->delete(), '23514');
    }

    public function test_the_confirmed_balance_gate_and_reservation_protection(): void
    {
        $f = $this->fixture('Synthetic Leave Gate', amount: '3');
        $this->actAs($f['employee_user'], $f['company']);
        $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-08'])->assertCreated();
        $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-10'])->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'The request needs 2.0 days but only 1.0 confirmed days are available after pending reservations.');

        $this->actAs($f['writer'], $f['company']);
        $this->postJson('/api/leave-positions/'.$f['position']->id.'/movements', ['amount' => '1.5', 'direction' => 'debit', 'reason' => 'Synthetic HR correction'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reverses_movement_id.0', 'This debit would reduce the confirmed balance below the days reserved by pending leave requests.');
        $this->postJson('/api/leave-positions/'.$f['position']->id.'/movements', ['amount' => '1', 'direction' => 'debit', 'reason' => 'Synthetic HR correction'])->assertCreated();

        $this->actAs($f['employee_user'], $f['company']);
        $other = LeaveType::query()->create(['company_id' => $f['company']->id, 'name' => 'Synthetic Unconfirmed', 'status' => 'Active']);
        $this->submit($f, ['leave_type_id' => $other->id, 'start_date' => '2026-09-14', 'end_date' => '2026-09-14'])->assertUnprocessable()->assertJsonPath('errors.leave_type_id.0', 'No confirmed leave balance covers the requested dates.');
        $this->submit($f, ['start_date' => '2026-12-31', 'end_date' => '2027-01-01'])->assertUnprocessable()->assertJsonPath('errors.end_date.0', 'The request crosses the end of the confirmed balance period on 2026-12-31. Submit separate applications.');
        AttendancePeriod::query()->create(['company_id' => $f['company']->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => $f['writer']->id, 'finalized_at' => now()]);
        $this->submit($f, ['start_date' => '2026-08-31', 'end_date' => '2026-08-31'])->assertUnprocessable()->assertJsonPath('errors.start_date.0', 'The requested dates are inside a finalized attendance period.');
        ShiftAssignmentCandidate::query()->where('employee_id', $f['employee']->id)->delete();
        $this->submit($f, ['start_date' => '2026-09-14', 'end_date' => '2026-09-14'])->assertUnprocessable()->assertJsonValidationErrors(['start_date']);
        $f['type']->forceFill(['status' => 'withdrawn'])->save();
        $this->submit($f, ['start_date' => '2026-09-14', 'end_date' => '2026-09-14'])->assertUnprocessable()->assertJsonPath('errors.leave_type_id.0', 'This leave type is withdrawn and accepts no new applications.');
        $this->assertSame(1, LeaveRequest::query()->where('employee_id', $f['employee']->id)->count());
    }

    public function test_one_level_approval_deducts_once_and_rejection_or_withdrawal_release_the_reservation(): void
    {
        $f = $this->fixture('Synthetic Leave One Level');
        $this->actAs($f['employee_user'], $f['company']);
        $approved = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-08'])->json('id');
        $rejected = $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-09'])->json('id');
        $withdrawn = $this->submit($f, ['start_date' => '2026-09-10', 'end_date' => '2026-09-10'])->json('id');

        $this->postJson('/api/leave-requests/'.$approved.'/decision', ['decision' => 'approved', 'note' => 'Own'])->assertForbidden();
        $this->actAs($f['approver1'], $f['company']);
        $this->assertSame([$approved, $rejected, $withdrawn], collect($this->getJson('/api/leave-approvals')->assertOk()->json('data'))->pluck('id')->all());
        $this->decide($approved, 'approved')->assertOk()->assertJsonPath('state', 'approved')->assertJsonPath('approvals.0.acted_by_user_id', $f['approver1']->id);
        $this->decide($approved, 'approved')->assertUnprocessable();
        $this->decide($rejected, 'rejected')->assertOk()->assertJsonPath('state', 'rejected');
        $this->postJson('/api/leave-requests/'.$withdrawn.'/withdraw', ['note' => 'Approver attempt'])->assertUnprocessable()->assertJsonValidationErrors(['request']);

        $this->actAs($f['employee_user'], $f['company']);
        $this->postJson('/api/leave-requests/'.$withdrawn.'/withdraw', ['note' => 'Plans changed'])->assertOk()->assertJsonPath('state', 'withdrawn');
        $this->postJson('/api/leave-requests/'.$approved.'/withdraw', ['note' => 'Too late'])->assertUnprocessable();

        $deductions = LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->get();
        $this->assertCount(1, $deductions);
        $this->assertSame([$approved, 'debit', 2.0, true], [$deductions[0]->leave_request_id, $deductions[0]->direction, (float) $deductions[0]->amount, $deductions[0]->counts_toward_balance]);
        $balance = $this->getJson('/api/my-leave-balance?leave_type_id='.$f['type']->id.'&on=2026-09-01')->json('balance');
        $this->assertSame([8.0, 0.0, 8.0], [(float) $balance['available'], (float) $balance['reserved'], (float) $balance['available_to_request']]);
        $this->assertSame(0, LeaveRequestDay::query()->whereIn('leave_request_id', [$rejected, $withdrawn])->where('active', true)->count());
        $this->assertSame(4, LeaveRequestDay::query()->where('leave_request_id', $approved)->where('active', true)->count());
        $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-10'])->assertCreated();
        $this->assertSame(
            [AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTED, AuditEvent::ACTION_LEAVE_REQUEST_APPROVED],
            AuditEvent::query()->where('subject_id', $approved)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all(),
        );
    }

    public function test_two_level_approval_is_ordered_with_maker_checker_and_keeps_its_snapshot(): void
    {
        $f = $this->fixture('Synthetic Leave Two Levels', levels: 2);
        $this->actAs($f['employee_user'], $f['company']);
        $requestId = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->assertJsonPath('required_levels', 2)->json('id');
        LeaveApprovalSetting::query()->whereKey($f['company']->id)->update(['approval_levels' => 1]);

        $this->actAs($f['approver2'], $f['company']);
        $this->assertSame([], $this->getJson('/api/leave-approvals')->json('data'));
        $this->decide($requestId, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'You hold no leave approver grant for level 1 in this company.');
        LeaveApprover::query()->insert(['company_id' => $f['company']->id, 'user_id' => $f['approver1']->id, 'approval_level' => 2, 'authorized_at' => now()]);
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($requestId, 'approved')->assertOk()->assertJsonPath('state', 'pending')->assertJsonPath('approved_levels', 1);
        $this->assertSame(0, LeavePositionMovement::query()->where('leave_request_id', $requestId)->count());
        $this->decide($requestId, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'The level-2 approver must differ from the level-1 approver.');

        $this->actAs($f['approver2'], $f['company']);
        $this->assertSame([$requestId], collect($this->getJson('/api/leave-approvals?level=2')->json('data'))->pluck('id')->all());
        $this->decide($requestId, 'approved')->assertOk()->assertJsonPath('state', 'approved')->assertJsonPath('approved_levels', 2)->assertJsonCount(2, 'approvals');
        $this->assertSame(1, LeavePositionMovement::query()->where('leave_request_id', $requestId)->count());

        $submitter = $this->member($f['company']);
        LeaveRequestSubmitter::query()->insert(['company_id' => $f['company']->id, 'user_id' => $submitter->id, 'authorized_at' => now()]);
        LeaveApprover::query()->insert(['company_id' => $f['company']->id, 'user_id' => $submitter->id, 'approval_level' => 1, 'authorized_at' => now()]);
        $this->actAs($submitter, $f['company']);
        $assisted = $this->postJson('/api/leave-requests/assisted', ['employee_id' => $f['employee']->id, 'leave_type_id' => $f['type']->id, 'start_date' => '2026-09-08', 'end_date' => '2026-09-08', 'day_portion' => 'full', 'reason' => 'Synthetic HR-assisted'])
            ->assertCreated()
            ->assertJsonPath('submission_channel', 'assisted')
            ->assertJsonPath('submitted_by_user_id', $submitter->id)
            ->assertJsonPath('employee_id', $f['employee']->id)
            ->assertJsonPath('required_levels', 1)
            ->json('id');
        $this->decide($assisted, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'An approver cannot act on a request they submitted or their own leave.');
        LeaveApprover::query()->insert(['company_id' => $f['company']->id, 'user_id' => $f['employee_user']->id, 'approval_level' => 1, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $this->decide($assisted, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'An approver cannot act on a request they submitted or their own leave.');
        $this->postJson('/api/leave-requests/'.$assisted.'/withdraw', ['note' => 'Employee withdraws'])->assertOk()->assertJsonPath('state', 'withdrawn');
    }

    public function test_hr_assisted_submission_needs_its_own_grant(): void
    {
        $f = $this->fixture('Synthetic Leave Assisted');
        $payload = ['employee_id' => $f['employee']->id, 'leave_type_id' => $f['type']->id, 'start_date' => '2026-09-07', 'end_date' => '2026-09-07', 'day_portion' => 'full', 'reason' => 'Synthetic'];

        $this->actAs($f['writer'], $f['company']);
        $this->postJson('/api/leave-requests/assisted', $payload)->assertForbidden();
        $this->postJson('/api/leave-requests', $payload)->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->postJson('/api/leave-requests', array_diff_key($payload, ['employee_id' => true]))->assertUnprocessable()->assertJsonPath('errors.employee_id.0', 'Your account is not linked to an employee record in this company.');

        LeaveRequestSubmitter::query()->insert(['company_id' => $f['company']->id, 'user_id' => $f['employee_user']->id, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $this->postJson('/api/leave-requests/assisted', $payload)->assertUnprocessable()->assertJsonPath('errors.employee_id.0', 'Submit your own leave through self-service.');
        $this->assertSame(0, LeaveRequest::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_database_guards_protect_the_state_machine_and_the_ledger(): void
    {
        $f = $this->fixture('Synthetic Leave Guards');
        $this->actAs($f['employee_user'], $f['company']);
        $pending = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->json('id');
        $other = $this->employee($f['company'], 'LR-9');

        $this->assertRefused(fn () => LeavePositionMovement::query()->create(['company_id' => $f['company']->id, 'leave_position_id' => $f['position']->id, 'leave_request_id' => $pending, 'amount' => '1', 'direction' => 'debit', 'reason' => 'Early', 'acting_user_id' => $f['writer']->id, 'recorded_at' => now()]), '23514');
        $this->assertRefused(fn () => DB::table('leave_requests')->where('id', $pending)->update(['state' => 'approved', 'approved_levels' => 1, 'closed_by_user_id' => DB::raw('submitted_by_user_id'), 'closed_at' => now()]), '23514');
        $this->assertRefused(fn () => DB::table('leave_request_days')->where('leave_request_id', $pending)->update(['active' => false]), '23514');
        $this->assertRefused(fn () => DB::table('leave_requests')->where('id', $pending)->delete(), '23514');
        $this->assertRefused(fn () => DB::table('leave_requests')->where('id', $pending)->update(['requested_days' => 3]), '23514');
        $this->assertRefused(fn () => DB::table('leave_request_days')->insert(['company_id' => $f['company']->id, 'leave_request_id' => $pending, 'employee_id' => $other->id, 'leave_date' => '2026-09-07', 'slot' => 'first_half', 'day_kind' => 'working', 'chargeable' => true, 'amount' => 0.5, 'active' => true, 'created_at' => now()]), '23505');

        $this->actAs($f['approver1'], $f['company']);
        $this->decide($pending, 'approved')->assertOk();
        $deduction = LeavePositionMovement::query()->where('leave_request_id', $pending)->sole();
        $this->assertRefused(fn () => DB::table('leave_request_approvals')->where('leave_request_id', $pending)->delete(), '23514');
        $this->assertRefused(fn () => DB::table('leave_position_movements')->where('id', $deduction->id)->update(['amount' => 0.5]), '23514');
        $this->actAs($f['writer'], $f['company']);
        $this->postJson('/api/leave-positions/'.$f['position']->id.'/movements', ['amount' => '1', 'direction' => 'credit', 'reason' => 'Undo', 'reverses_movement_id' => $deduction->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reverses_movement_id.0', 'An approved leave deduction is reversed only by cancelling the leave request.');
        $this->assertSame(1, LeavePositionMovement::query()->where('leave_position_id', $f['position']->id)->count());

        $this->assertRefused(function () use ($f): void {
            DB::table('leave_requests')->insert([
                'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'employee_id' => $f['employee']->id,
                'leave_type_id' => $f['type']->id, 'leave_position_id' => $f['position']->id, 'start_date' => '2026-09-14', 'end_date' => '2026-09-14',
                'day_portion' => 'full', 'requested_days' => 1, 'reason' => 'No day snapshot', 'state' => 'pending', 'required_levels' => 1, 'approved_levels' => 0,
                'submission_channel' => 'self', 'submitted_by_user_id' => $f['employee_user']->id, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::statement('SET CONSTRAINTS leave_requests_effects_check IMMEDIATE');
        }, '23514');
        DB::statement('SET CONSTRAINTS leave_requests_effects_check DEFERRED');
    }

    public function test_requests_stay_inside_the_company(): void
    {
        $north = $this->fixture('Synthetic Leave North');
        $this->actAs($north['employee_user'], $north['company']);
        $requestId = $this->submit($north, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->json('id');
        $south = $this->fixture('Synthetic Leave South');

        $this->actAs($south['approver1'], $south['company']);
        $this->getJson('/api/leave-requests/'.$requestId)->assertNotFound();
        $this->decide($requestId, 'approved')->assertUnprocessable()->assertJsonPath('errors.request.0', 'This leave request does not belong to the active company.');
        $this->assertSame([], $this->getJson('/api/leave-approvals')->json('data'));
        $this->actAs($south['employee_user'], $south['company']);
        $this->postJson('/api/leave-requests/'.$requestId.'/withdraw', ['note' => 'Other company'])->assertUnprocessable();
        $this->submit($south, ['leave_type_id' => $north['type']->id, 'start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->assertUnprocessable()->assertJsonValidationErrors(['leave_type_id']);
        $this->actAs($north['writer'], $north['company']);
        $this->getJson('/api/leave-requests/'.$requestId)->assertOk();
        $this->getJson('/api/leave-approvals')->assertForbidden();
        $this->postJson('/api/leave-requests/'.$requestId.'/decision', ['decision' => 'approved', 'note' => 'Writer'])->assertForbidden();
        $this->assertSame('pending', LeaveRequest::query()->find($requestId)->state);
    }

    public function test_workspace_endpoints_follow_existing_grants_and_the_company(): void
    {
        $f = $this->fixture('Synthetic Leave Workspace');
        $this->actAs($f['employee_user'], $f['company']);
        $this->getJson('/api/leave-access')->assertOk()
            ->assertJsonPath('employee.id', $f['employee']->id)
            ->assertJsonPath('writer', false)
            ->assertJsonPath('confirmer', false)
            ->assertJsonPath('submitter', false)
            ->assertJsonPath('approver_levels', []);
        $balances = $this->getJson('/api/my-leave-balances?on=2026-09-01')->assertOk()->json('data');
        $this->assertSame([['Synthetic Annual', 10.0]], array_map(fn (array $row): array => [$row['leave_type_name'], (float) $row['available_to_request']], $balances));
        $requestId = $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-07'])->json('id');
        $this->getJson('/api/leave-requests')->assertForbidden();
        $this->getJson('/api/employee-leave-balances?employee_id='.$f['employee']->id)->assertForbidden();

        $this->actAs($f['approver1'], $f['company']);
        $this->getJson('/api/leave-access')->assertOk()->assertJsonPath('employee', null)->assertJsonPath('approver_levels', [1]);
        $this->decide($requestId, 'approved')->assertOk();

        $this->actAs($f['writer'], $f['company']);
        $this->getJson('/api/leave-access')->assertOk()->assertJsonPath('writer', true)->assertJsonPath('approver_levels', []);
        $this->getJson('/api/my-leave-balances')->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $overview = $this->getJson('/api/leave-requests?state=approved&employee_id='.$f['employee']->id)->assertOk();
        $this->assertSame([[$requestId, 'Synthetic Annual', 'Synthetic LR-1']], array_map(fn (array $row): array => [$row['id'], $row['leave_type_name'], $row['employee_name']], $overview->json('data')));
        $this->getJson('/api/leave-requests?state=pending')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/leave-requests/'.$requestId)->assertOk()
            ->assertJsonPath('submitted_by_name', 'Synthetic Clerk')
            ->assertJsonPath('approvals.0.acted_by_name', 'Synthetic Clerk');
        $this->assertSame(9.0, (float) $this->getJson('/api/employee-leave-balances?employee_id='.$f['employee']->id.'&on=2026-09-01')->assertOk()->json('data.0.available'));
        $this->getJson('/api/leave-positions')->assertOk()->assertJsonPath('data.0.leave_type_name', 'Synthetic Annual')->assertJsonPath('data.0.employee_code', 'SYN-LR-1');

        $south = $this->fixture('Synthetic Leave Workspace South');
        $this->actAs($south['writer'], $south['company']);
        $this->assertSame([], $this->getJson('/api/leave-requests')->assertOk()->json('data'));
        $this->getJson('/api/leave-requests/'.$requestId)->assertNotFound();
        $this->getJson('/api/employee-leave-balances?employee_id='.$f['employee']->id)->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
    }

    public function test_leave_commands_are_local_audited_and_company_scoped(): void
    {
        $f = $this->fixture('Synthetic Leave Commands', levels: 1);
        $user = $this->member($f['company']);
        $outsider = User::query()->create(['name' => 'Synthetic Outsider', 'email' => 'outsider-'.strtolower($f['company']->id).'@example.test', 'password' => 'synthetic-passphrase-1']);

        $this->artisan('hrms:set-leave-approval-levels', ['--company' => $f['company']->id, '--levels' => 2])->expectsOutputToContain('only when APP_ENV is local')->assertFailed();
        $this->app['env'] = 'local';
        $this->artisan('hrms:set-leave-approval-levels', ['--company' => $f['company']->id, '--levels' => 3])->assertFailed();
        $this->artisan('hrms:set-leave-approval-levels', ['--company' => $f['company']->id, '--levels' => 2])->assertSuccessful();
        $this->assertSame(2, LeaveApprovalSetting::query()->find($f['company']->id)->approval_levels);
        $this->grant('hrms:authorize-leave-approver', $outsider->email, $f['company'], ['--level' => 1, '--operation' => 'grant'])->assertFailed();
        $this->grant('hrms:authorize-leave-approver', $user->email, $f['company'], ['--level' => 2, '--operation' => 'grant'])->assertSuccessful();
        $this->grant('hrms:authorize-leave-approver', $user->email, $f['company'], ['--level' => 2, '--operation' => 'grant'])->expectsOutputToContain('Nothing changed')->assertSuccessful();
        $this->grant('hrms:authorize-leave-request-submitter', $user->email, $f['company'], ['--operation' => 'grant'])->assertSuccessful();
        $this->grant('hrms:authorize-leave-request-submitter', $user->email, $f['company'], ['--operation' => 'revoke'])->assertSuccessful();

        $this->assertTrue(LeaveApprover::query()->where('user_id', $user->id)->where('approval_level', 2)->exists());
        $this->assertFalse(LeaveRequestSubmitter::query()->where('user_id', $user->id)->exists());
        $this->assertFalse(LeaveBalanceConfirmer::query()->where('user_id', $user->id)->exists());
        $this->assertSame(
            [AuditEvent::ACTION_LEAVE_APPROVER_GRANTED, AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTER_GRANTED, AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTER_REVOKED],
            AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_LEAVE_GRANT)->where('subject_id', $user->id)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all(),
        );
        $this->assertSame(1, AuditEvent::query()->where('action_kind', AuditEvent::ACTION_LEAVE_APPROVAL_LEVELS_SET)->where('company_id', $f['company']->id)->count());
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function grant(string $command, string $email, Company $company, array $options): PendingCommand
    {
        return $this->artisan($command, ['--email' => $email, '--company' => $company->id] + $options);
    }
}
