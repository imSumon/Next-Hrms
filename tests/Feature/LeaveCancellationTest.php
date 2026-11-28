<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePeriod;
use App\Models\AuditEvent;
use App\Models\LeaveCancellationRequest;
use App\Models\LeaveCancellationReviewer;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\LeaveRequestSubmitter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * LEAVE-CORE-04 on synthetic data: cancellation of approved leave.
 */
class LeaveCancellationTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    public function test_an_approved_cancellation_reverses_the_deduction_once_and_releases_the_days(): void
    {
        $f = $this->fixture('Synthetic Cancel Approve');
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $deduction = LeavePositionMovement::query()->where('leave_request_id', $leaveId)->sole();

        $this->actAs($f['employee_user'], $f['company']);
        $this->requestCancellation($leaveId, ' ')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $requested = $this->requestCancellation($leaveId, 'Plans changed')->assertCreated()
            ->assertJsonPath('state', 'approved')
            ->assertJsonPath('cancellations.0.state', 'pending')
            ->assertJsonPath('cancellations.0.request_channel', 'self');
        $this->assertSame(8.0, $this->available($f));
        $this->assertSame(4, LeaveRequestDay::query()->where('leave_request_id', $leaveId)->where('active', true)->count());
        $this->requestCancellation($leaveId, 'Again')->assertUnprocessable()->assertJsonPath('errors.request.0', 'A cancellation request for this leave is already waiting for review.');

        $reviewer = $this->reviewer($f);
        $this->decideCancellation($requested->json('cancellations.0.id'), 'approved')->assertOk()
            ->assertJsonPath('state', 'cancelled')
            ->assertJsonPath('cancellations.0.state', 'approved')
            ->assertJsonPath('cancellations.0.closed_by_user_id', $reviewer->id)
            ->assertJsonPath('cancellations.0.attendance_impact_state', 'none')
            ->assertJsonPath('approvals.0.decision', 'approved');

        $movements = LeavePositionMovement::query()->where('leave_request_id', $leaveId)->orderBy('recorded_at')->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame([$deduction->id, 'debit', 2.0], [$movements[0]->id, $movements[0]->direction, (float) $movements[0]->amount]);
        $this->assertSame([$deduction->id, 'credit', 2.0, true], [$movements[1]->reverses_movement_id, $movements[1]->direction, (float) $movements[1]->amount, $movements[1]->counts_toward_balance]);
        $this->assertSame(10.0, $this->available($f));
        $this->assertSame(0, LeaveRequestDay::query()->where('leave_request_id', $leaveId)->where('active', true)->count());
        $this->assertSame(
            [AuditEvent::ACTION_LEAVE_CANCELLATION_REQUESTED, AuditEvent::ACTION_LEAVE_CANCELLATION_APPROVED],
            AuditEvent::query()->where('subject_id', $requested->json('cancellations.0.id'))->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all(),
        );
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $leaveId)->where('action_kind', AuditEvent::ACTION_LEAVE_REQUEST_CANCELLED)->count());

        $this->actAs($f['employee_user'], $f['company']);
        $this->requestCancellation($leaveId, 'Once more')->assertUnprocessable()->assertJsonPath('errors.request.0', 'Only approved leave can be cancelled.');
        $this->submit($f, ['start_date' => '2026-09-07', 'end_date' => '2026-09-08'])->assertCreated();
        $this->assertRefused(fn () => LeavePositionMovement::query()->create(['company_id' => $f['company']->id, 'leave_position_id' => $f['position']->id, 'leave_request_id' => $leaveId, 'reverses_movement_id' => $deduction->id, 'amount' => '2', 'direction' => 'credit', 'reason' => 'Twice', 'acting_user_id' => $reviewer->id, 'recorded_at' => now()]), '23505');
        $this->assertRefused(fn () => DB::table('leave_position_movements')->where('id', $deduction->id)->update(['amount' => 0.5]), '23514');
        $this->assertRefused(fn () => DB::table('leave_cancellation_requests')->where('id', $requested->json('cancellations.0.id'))->update(['close_note' => 'Rewritten']), '23514');
    }

    public function test_rejection_and_withdrawal_leave_the_approved_leave_unchanged(): void
    {
        $f = $this->fixture('Synthetic Cancel Reject');
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $this->actAs($f['employee_user'], $f['company']);
        $first = $this->requestCancellation($leaveId, 'Maybe not needed')->json('cancellations.0.id');

        $this->reviewer($f);
        $this->postJson('/api/leave-cancellations/'.$first.'/decision', ['decision' => 'rejected', 'note' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['note']);
        $this->decideCancellation($first, 'rejected')->assertOk()->assertJsonPath('state', 'approved')->assertJsonPath('cancellations.0.state', 'rejected');
        $this->assertSame(9.0, $this->available($f));
        $this->assertSame(1, LeavePositionMovement::query()->where('leave_request_id', $leaveId)->count());

        $this->actAs($f['employee_user'], $f['company']);
        $second = $this->requestCancellation($leaveId, 'Asking again')->assertCreated()->json('cancellations.1.id');
        $this->postJson('/api/leave-cancellations/'.$second.'/withdraw', ['note' => 'I will take the leave'])->assertOk()->assertJsonPath('cancellations.1.state', 'withdrawn');
        $this->reviewer($f);
        $this->decideCancellation($second, 'approved')->assertUnprocessable()->assertJsonPath('errors.cancellation.0', 'This cancellation request is already withdrawn.');
        $this->assertSame([LeaveRequest::APPROVED, 9.0], [LeaveRequest::query()->find($leaveId)->state, $this->available($f)]);
    }

    public function test_hr_assisted_requests_and_reviewer_maker_checker(): void
    {
        $f = $this->fixture('Synthetic Cancel Assisted');
        $leaveId = $this->approvedLeave($f, '2026-09-07', '2026-09-07');
        $outsider = $this->member($f['company']);
        $this->requestCancellation($leaveId, 'Not my leave')->assertUnprocessable()->assertJsonPath('errors.request.0', 'Only the employee or an HR-assisted submitter can request cancellation of this leave.');

        $submitter = $this->member($f['company']);
        LeaveRequestSubmitter::query()->insert(['company_id' => $f['company']->id, 'user_id' => $submitter->id, 'authorized_at' => now()]);
        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $submitter->id, 'authorized_at' => now()]);
        $this->actAs($submitter, $f['company']);
        $cancellation = $this->requestCancellation($leaveId, 'Employee asked HR')->assertCreated()
            ->assertJsonPath('cancellations.0.request_channel', 'assisted')
            ->assertJsonPath('cancellations.0.requested_by_user_id', $submitter->id)
            ->json('cancellations.0.id');
        $this->decideCancellation($cancellation, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'A reviewer cannot decide a cancellation they requested or one for their own leave.');

        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $f['employee_user']->id, 'authorized_at' => now()]);
        $this->actAs($f['employee_user'], $f['company']);
        $this->decideCancellation($cancellation, 'approved')->assertUnprocessable()->assertJsonPath('errors.decision.0', 'A reviewer cannot decide a cancellation they requested or one for their own leave.');
        $this->actAs($outsider, $f['company']);
        $this->decideCancellation($cancellation, 'approved')->assertForbidden();
        $this->getJson('/api/leave-cancellations')->assertForbidden();

        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $f['approver1']->id, 'authorized_at' => now()]);
        $this->actAs($f['approver1'], $f['company']);
        $this->assertSame([$cancellation], collect($this->getJson('/api/leave-cancellations')->assertOk()->json('data'))->pluck('id')->all());
        $this->getJson('/api/leave-access')->assertJsonPath('cancellation_reviewer', true);
        $this->decideCancellation($cancellation, 'approved')->assertOk()->assertJsonPath('state', 'cancelled');
    }

    public function test_finalized_attendance_blocks_cancellation_and_calculated_days_are_flagged_not_recalculated(): void
    {
        $f = $this->fixture('Synthetic Cancel Attendance');
        $flagged = $this->approvedLeave($f, '2026-09-07', '2026-09-08');
        $late = $this->approvedLeave($f, '2026-09-21', '2026-09-21');
        $finalized = $this->approvedLeave($f, '2026-10-05', '2026-10-05');
        $reviewer = $this->reviewer($f);
        app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-07');
        $versions = AttendanceDayResultVersion::query()->where('employee_id', $f['employee']->id)->pluck('id')->all();
        AttendancePeriod::query()->create(['company_id' => $f['company']->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'period_state' => 'finalized', 'finalized_by_user_id' => $reviewer->id, 'finalized_at' => now()]);

        $this->actAs($f['employee_user'], $f['company']);
        $this->requestCancellation($finalized, 'Too late')->assertUnprocessable()->assertJsonPath('errors.request.0', 'The leave dates are inside a finalized attendance period and cannot be cancelled.');
        $flaggedCancellation = $this->requestCancellation($flagged, 'Back at work')->assertCreated()
            ->assertJsonPath('attendance_impact_preview.0.work_date', '2026-09-07')
            ->json('cancellations.0.id');
        $lateCancellation = $this->requestCancellation($late, 'Back at work')->json('cancellations.0.id');
        AttendancePeriod::query()->create(['company_id' => $f['company']->id, 'period_start' => '2026-09-15', 'period_end' => '2026-09-30', 'period_state' => 'finalized', 'finalized_by_user_id' => $reviewer->id, 'finalized_at' => now()]);

        $this->actAs($reviewer, $f['company']);
        $this->decideCancellation($lateCancellation, 'approved')->assertUnprocessable()->assertJsonPath('errors.request.0', 'The leave dates are inside a finalized attendance period and cannot be cancelled.');
        $this->assertSame(LeaveRequest::APPROVED, LeaveRequest::query()->find($late)->state);
        $approved = $this->decideCancellation($flaggedCancellation, 'approved')->assertOk()
            ->assertJsonPath('cancellations.0.attendance_impact_state', 'pending_review')
            ->assertJsonPath('cancellations.0.attendance_impact.0.work_date', '2026-09-07');
        $this->assertSame($versions[0], $approved->json('cancellations.0.attendance_impact.0.current_version_id'));
        $this->assertSame($versions, AttendanceDayResultVersion::query()->where('employee_id', $f['employee']->id)->pluck('id')->all());
    }

    public function test_cancellation_stays_inside_the_company_and_the_database_guards_hold(): void
    {
        $north = $this->fixture('Synthetic Cancel North');
        $leaveId = $this->approvedLeave($north, '2026-09-07', '2026-09-07');
        $this->actAs($north['employee_user'], $north['company']);
        $cancellation = $this->requestCancellation($leaveId, 'Synthetic')->json('cancellations.0.id');
        $south = $this->fixture('Synthetic Cancel South');
        $southReviewer = $this->reviewer($south);

        $this->assertSame([], $this->getJson('/api/leave-cancellations')->assertOk()->json('data'));
        $this->decideCancellation($cancellation, 'approved')->assertUnprocessable()->assertJsonPath('errors.cancellation.0', 'This cancellation request does not belong to the active company.');
        $this->actAs($south['employee_user'], $south['company']);
        $this->requestCancellation($leaveId, 'Other company')->assertUnprocessable()->assertJsonPath('errors.request.0', 'This leave request does not belong to the active company.');

        $this->assertRefused(fn () => DB::table('leave_requests')->where('id', $leaveId)->update(['state' => 'cancelled']), '23514');
        $this->assertRefused(fn () => DB::table('leave_cancellation_requests')->insert(['id' => strtoupper((string) Str::ulid()), 'company_id' => $north['company']->id, 'leave_request_id' => $leaveId, 'employee_id' => $north['employee']->id, 'state' => 'pending', 'request_channel' => 'self', 'reason' => 'Duplicate', 'requested_by_user_id' => $north['employee_user']->id, 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now()]), '23505');
        $this->assertRefused(fn () => DB::table('leave_cancellation_requests')->where('id', $cancellation)->update(['state' => 'approved', 'closed_by_user_id' => $southReviewer->id, 'closed_at' => now(), 'close_note' => 'Cross company', 'attendance_impact' => '[]', 'attendance_impact_state' => 'none']), '42501');
        $this->assertRefused(fn () => DB::table('leave_cancellation_requests')->where('id', $cancellation)->delete(), '23514');
        $this->assertSame(LeaveCancellationRequest::PENDING, LeaveCancellationRequest::query()->find($cancellation)->state);
    }

    public function test_the_reviewer_grant_command_is_local_and_audited(): void
    {
        $f = $this->fixture('Synthetic Cancel Command');
        $user = $this->member($f['company']);
        $this->artisan('hrms:authorize-leave-cancellation-reviewer', ['--email' => $user->email, '--company' => $f['company']->id, '--operation' => 'grant'])->expectsOutputToContain('only when APP_ENV is local')->assertFailed();
        $this->app['env'] = 'local';
        $this->artisan('hrms:authorize-leave-cancellation-reviewer', ['--email' => $user->email, '--company' => $f['company']->id, '--operation' => 'grant'])->assertSuccessful();
        $this->artisan('hrms:authorize-leave-cancellation-reviewer', ['--email' => $user->email, '--company' => $f['company']->id, '--operation' => 'revoke'])->assertSuccessful();

        $this->assertFalse(LeaveCancellationReviewer::query()->where('user_id', $user->id)->exists());
        $this->assertSame(
            [AuditEvent::ACTION_LEAVE_CANCELLATION_REVIEWER_GRANTED, AuditEvent::ACTION_LEAVE_CANCELLATION_REVIEWER_REVOKED],
            AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_LEAVE_GRANT)->where('subject_id', $user->id)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approvedLeave(array $f, string $from, string $to): string
    {
        $this->actAs($f['employee_user'], $f['company']);
        $leaveId = $this->submit($f, ['start_date' => $from, 'end_date' => $to])->assertCreated()->json('id');
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($leaveId, 'approved')->assertOk()->assertJsonPath('state', 'approved');

        return $leaveId;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function reviewer(array $f): User
    {
        $reviewer = $this->member($f['company']);
        LeaveCancellationReviewer::query()->insert(['company_id' => $f['company']->id, 'user_id' => $reviewer->id, 'authorized_at' => now()]);

        return $reviewer;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function available(array $f): float
    {
        return (float) DB::selectOne(
            "SELECT (p.proposed_amount + coalesce(sum(CASE WHEN m.direction = 'credit' THEN m.amount ELSE -m.amount END), 0))::text AS available
            FROM leave_positions p
            LEFT JOIN leave_position_movements m ON m.leave_position_id = p.id AND m.counts_toward_balance
            WHERE p.id = ?
            GROUP BY p.proposed_amount",
            [$f['position']->id],
        )->available;
    }

    private function requestCancellation(string $leaveId, string $reason): TestResponse
    {
        return $this->postJson('/api/leave-requests/'.$leaveId.'/cancellation', ['reason' => $reason]);
    }

    private function decideCancellation(string $cancellationId, string $decision): TestResponse
    {
        return $this->postJson('/api/leave-cancellations/'.$cancellationId.'/decision', ['decision' => $decision, 'note' => 'Synthetic '.$decision]);
    }
}
