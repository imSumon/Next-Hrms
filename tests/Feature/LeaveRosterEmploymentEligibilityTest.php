<?php

namespace Tests\Feature;

use App\Models\AttendanceLeaveImpact;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmploymentEpisode;
use App\Models\LeavePositionMovement;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestSubmitter;
use App\Models\PunchRecordingWriter;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Models\User;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-FIX-03 (H8-F1 / H8-F2) on synthetic data: leave and roster follow employment episodes
 * (joining and last working dates included; gaps and dates outside employment refused),
 * through the shared EmploymentEligibility service. Nothing existing is changed automatically.
 */
class LeaveRosterEmploymentEligibilityTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    /** These tests record their own employment episodes. */
    protected function syntheticEmploymentEpisodes(): bool
    {
        return false;
    }

    // ----- H8-F1: leave -----

    public function test_leave_submission_follows_joining_separation_gap_and_rehire(): void
    {
        $f = $this->leaveFixture('Synthetic Leave Eligibility');
        $this->actAs($f['employee_user'], $f['company']);
        $before = $this->leaveState($f);

        $refused = [
            'before joining' => ['2026-02-26', '2026-02-26', 'full'],
            'after the last working date' => ['2026-09-14', '2026-09-14', 'full'],
            'in the employment gap' => ['2026-09-16', '2026-09-16', 'full'],
            'multi-day across the separation' => ['2026-09-09', '2026-09-14', 'full'],
            'half day after the last working date' => ['2026-09-14', '2026-09-14', 'first_half'],
        ];
        foreach ($refused as $case => [$from, $to, $portion]) {
            $response = $this->submit($f, ['start_date' => $from, 'end_date' => $to, 'day_portion' => $portion])->assertUnprocessable();
            $this->assertStringContainsString('The leave includes dates outside employment: SYN-LR-1', (string) $response->json('errors.start_date.0'), $case);
        }
        $multi = (string) $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-14'])->json('errors.start_date.0');
        $this->assertStringContainsString('SYN-LR-1 2026-09-11 (outside employment)', $multi);
        $this->assertStringNotContainsString('2026-09-10', $multi);
        // Refusals create no request, day, balance movement, attendance impact or audit event.
        $this->assertSame($before, $this->leaveState($f));

        $this->submit($f, ['start_date' => '2026-03-02', 'end_date' => '2026-03-02'])->assertCreated();
        $this->submit($f, ['start_date' => '2026-09-10', 'end_date' => '2026-09-10'])->assertCreated();
        $this->submit($f, ['start_date' => '2026-09-21', 'end_date' => '2026-09-21', 'day_portion' => 'second_half'])->assertCreated();
        $this->submit($f, ['start_date' => '2026-09-22', 'end_date' => '2026-09-23'])->assertCreated();
        $this->assertSame(4, LeaveRequest::query()->where('employee_id', $f['employee']->id)->count());
    }

    public function test_final_approval_rechecks_employment_and_leaves_the_request_pending(): void
    {
        $f = $this->leaveFixture('Synthetic Leave Approval');
        $this->actAs($f['employee_user'], $f['company']);
        $late = $this->submit($f, ['start_date' => '2026-09-08', 'end_date' => '2026-09-08'])->assertCreated()->json('id');
        $kept = $this->submit($f, ['start_date' => '2026-09-03', 'end_date' => '2026-09-03'])->assertCreated()->json('id');

        // The separation is brought forward after submission.
        EmploymentEpisode::query()->where('employee_id', $f['employee']->id)->where('joining_date', '2026-03-02')->update(['last_working_date' => '2026-09-05']);
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($late, 'approved')->assertUnprocessable()
            ->assertJsonPath('errors.decision.0', 'This leave cannot be approved because it now includes dates outside employment: SYN-LR-1 2026-09-08 (outside employment). Attendance, leave and roster apply only from a joining date to a last working date, both included.');
        $this->assertSame(LeaveRequest::PENDING, LeaveRequest::query()->find($late)->state);
        $this->assertSame(0, LeavePositionMovement::query()->where('leave_request_id', $late)->count());
        $this->assertSame(0, AttendanceLeaveImpact::query()->where('employee_id', $f['employee']->id)->count());

        // The pending request can still be rejected; a request inside employment is approved normally.
        $this->decide($late, 'rejected')->assertOk()->assertJsonPath('state', LeaveRequest::REJECTED);
        $this->decide($kept, 'approved')->assertOk()->assertJsonPath('state', LeaveRequest::APPROVED);
        $this->assertSame(1, LeavePositionMovement::query()->where('leave_request_id', $kept)->where('direction', 'debit')->count());
    }

    public function test_every_affirmative_approval_level_rechecks_employment(): void
    {
        // ATT-FIX-03-F1 (D-H8-01): two approval levels.
        $f = $this->fixture('Synthetic Leave Two Levels', '10', 2);
        EmploymentEpisode::query()->create(['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'joining_date' => '2026-03-02', 'last_working_date' => null, 'episode_status' => 'Open']);
        $this->actAs($f['employee_user'], $f['company']);
        $blocked = $this->submit($f, ['start_date' => '2026-09-08', 'end_date' => '2026-09-08'])->assertCreated()->json('id');
        $eligible = $this->submit($f, ['start_date' => '2026-09-03', 'end_date' => '2026-09-03'])->assertCreated()->json('id');
        $withdrawn = $this->submit($f, ['start_date' => '2026-09-09', 'end_date' => '2026-09-09'])->assertCreated()->json('id');

        EmploymentEpisode::query()->where('employee_id', $f['employee']->id)->update(['last_working_date' => '2026-09-05', 'episode_status' => 'separated']);
        $this->actAs($f['approver1'], $f['company']);
        // Intermediate level: refused, nothing recorded, the request stays pending at level 0.
        $this->decide($blocked, 'approved')->assertUnprocessable()->assertJsonValidationErrors(['decision']);
        $this->assertSame([LeaveRequest::PENDING, 0], [LeaveRequest::query()->find($blocked)->state, LeaveRequest::query()->find($blocked)->approved_levels]);
        $this->assertSame(0, \App\Models\LeaveRequestApproval::query()->where('leave_request_id', $blocked)->count());
        // An eligible request moves through both levels as before.
        $this->decide($eligible, 'approved')->assertOk()->assertJsonPath('approved_levels', 1);
        $this->actAs($f['approver2'], $f['company']);
        $this->decide($eligible, 'approved')->assertOk()->assertJsonPath('state', LeaveRequest::APPROVED);
        $this->assertSame(1, LeavePositionMovement::query()->where('leave_request_id', $eligible)->count());
        $this->assertSame(0, LeavePositionMovement::query()->where('leave_request_id', $blocked)->count());
        // Rejection and withdrawal stay available.
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($blocked, 'rejected')->assertOk()->assertJsonPath('state', LeaveRequest::REJECTED);
        $this->actAs($f['employee_user'], $f['company']);
        $this->postJson('/api/leave-requests/'.$withdrawn.'/withdraw', ['note' => 'Synthetic withdrawal'])->assertOk()->assertJsonPath('state', LeaveRequest::WITHDRAWN);
    }

    public function test_assisted_leave_for_another_companys_employee_is_refused(): void
    {
        $f = $this->leaveFixture('Synthetic Leave North');
        $other = Company::query()->create(['company_name' => 'Synthetic Leave South', 'status' => 'Active']);
        $submitter = $this->signInFor($other, false);
        LeaveRequestSubmitter::query()->insert(['company_id' => $other->id, 'user_id' => $submitter->id, 'authorized_at' => now()]);
        $this->postJson('/api/leave-requests/assisted', ['employee_id' => $f['employee']->id, 'leave_type_id' => $f['type']->id, 'start_date' => '2026-09-22', 'end_date' => '2026-09-22', 'day_portion' => 'full', 'reason' => 'Synthetic'])
            ->assertUnprocessable();
        $this->assertSame(0, LeaveRequest::query()->where('employee_id', $f['employee']->id)->count());
    }

    // ----- H8-F2: roster -----

    public function test_roster_drafts_follow_employment_and_refuse_the_whole_batch(): void
    {
        $r = $this->rosterFixture('Synthetic Roster Eligibility');
        $refused = [
            'before joining' => [$r['joiner'], '2026-09-09'],
            'after separation' => [$r['leaver'], '2026-09-21'],
            'employment gap' => [$r['rehire'], '2026-09-10'],
        ];
        foreach ($refused as $case => [$employee, $date]) {
            $message = (string) $this->entries($r, [[$employee, $date]])->assertUnprocessable()->json('errors.entries.0');
            $this->assertStringContainsString($employee->employee_code.' '.$date.' (outside employment)', $message, $case);
        }
        // A batch with one ineligible entry saves nothing (no partial success, no date adjustment).
        $this->entries($r, [[$r['joiner'], '2026-09-10'], [$r['leaver'], '2026-09-25']])->assertUnprocessable();
        $this->assertSame(0, ShiftAssignmentCandidate::query()->where('company_id', $r['company']->id)->where('candidate_kind', 'roster')->count());

        $this->entries($r, [[$r['joiner'], '2026-09-10'], [$r['leaver'], '2026-09-20'], [$r['rehire'], '2026-09-21'], [$r['rehire'], '2026-09-05']])->assertCreated()->assertJsonCount(4, 'saved');

        // Another company's employee is refused as before.
        $other = $this->rosterFixture('Synthetic Roster Other');
        $this->entries($other, [[$r['joiner'], '2026-09-12']])->assertUnprocessable()->assertJsonPath('errors.entries.0', 'Every employee must belong to the active company.');
    }

    public function test_publication_rechecks_employment_keeps_the_draft_and_leaves_published_entries_alone(): void
    {
        $r = $this->rosterFixture('Synthetic Roster Publish');
        $published = $this->entries($r, [[$r['leaver'], '2026-09-14']])->assertCreated()->json('saved.0.id');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$published]])->assertOk()->assertJsonCount(1, 'published');
        $drafts = collect($this->entries($r, [[$r['leaver'], '2026-09-15'], [$r['joiner'], '2026-09-15']])->assertCreated()->json('saved'))->pluck('id', 'employee_id');

        // The separation is brought forward after the drafts were saved.
        EmploymentEpisode::query()->where('employee_id', $r['leaver']->id)->update(['last_working_date' => '2026-09-12']);
        $result = $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$drafts[$r['leaver']->id], $drafts[$r['joiner']->id]]])->assertOk();
        $result->assertJsonCount(1, 'published')->assertJsonPath('published.0.id', $drafts[$r['joiner']->id])
            ->assertJsonPath('skipped.0.entry_id', $drafts[$r['leaver']->id])
            ->assertJsonPath('skipped.0.reason', 'SYN-LEAVER 2026-09-15: the date is outside employment (joining to last working date), so this entry is not published and stays a draft.');
        $this->assertSame('draft', ShiftAssignmentCandidate::query()->find($drafts[$r['leaver']->id])->roster_state);

        // The earlier published entry is not changed; attendance does not count that day.
        $this->assertSame('published', ShiftAssignmentCandidate::query()->find($published)->roster_state);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $r['leaver']->id, 'work_date' => '2026-09-14'])->assertUnprocessable()->assertJsonValidationErrors(['work_date']);

        // ATT-FIX-03-F1 (D-H8-02/03): the monthly view flags both, read-only; the skipped draft stays visible.
        $month = $this->getJson('/api/roster/months/2026-09')->assertOk();
        $leaverRow = collect($month->json('employees.data'))->firstWhere('employee_code', 'SYN-LEAVER');
        $joinerRow = collect($month->json('employees.data'))->firstWhere('employee_code', 'SYN-JOINER');
        $this->assertSame(['published', true], [$leaverRow['entries']['2026-09-14']['roster_state'], $leaverRow['entries']['2026-09-14']['outside_employment']]);
        $this->assertSame(['draft', true], [$leaverRow['entries']['2026-09-15']['roster_state'], $leaverRow['entries']['2026-09-15']['outside_employment']]);
        $this->assertSame(['published', false], [$joinerRow['entries']['2026-09-15']['roster_state'], $joinerRow['entries']['2026-09-15']['outside_employment']]);
        $this->assertSame(['drafts' => 1, 'published' => 2, 'imported' => 0], $month->json('totals'));

        // Existing protection: a later draft never overwrites a published entry.
        $this->entries($r, [[$r['joiner'], '2026-09-15']])->assertOk()->assertJsonCount(1, 'skipped');
    }

    public function test_dated_shift_assignments_follow_employment_and_refuse_the_whole_batch(): void
    {
        $r = $this->rosterFixture('Synthetic Roster Assignment');
        $assign = fn (array $employees, string $from, ?string $to) => $this->postJson('/api/roster/assignments', ['employee_ids' => array_map(fn (Employee $e) => $e->id, $employees), 'shift_id' => $r['shift']->id, 'effective_from' => $from, 'effective_to' => $to, 'confirm_impact' => true]);

        $assign([$r['joiner']], '2026-09-09', null)->assertUnprocessable()->assertJsonValidationErrors(['employee_ids']);
        $assign([$r['rehire']], '2026-09-01', '2026-09-30')->assertUnprocessable();
        $assign([$r['joiner'], $r['leaver']], '2026-09-22', null)->assertUnprocessable();
        $this->assertSame(0, ShiftAssignmentCandidate::query()->where('company_id', $r['company']->id)->whereNotNull('effective_from')->count());

        $assign([$r['joiner'], $r['leaver']], '2026-09-10', '2026-09-20')->assertSuccessful()->assertJsonCount(2, 'assigned');
        // Open-ended from an eligible date is accepted even if the employee separates later.
        $assign([$r['rehire']], '2026-09-21', null)->assertSuccessful()->assertJsonCount(1, 'assigned');
    }

    /**
     * @return array<string, mixed>
     */
    private function leaveFixture(string $name): array
    {
        $f = $this->fixture($name, '10');
        // Employed 2026-03-02 to 2026-09-10, then rehired from 2026-09-21.
        EmploymentEpisode::query()->create(['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'joining_date' => '2026-03-02', 'last_working_date' => '2026-09-10', 'episode_status' => 'separated']);
        EmploymentEpisode::query()->create(['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'joining_date' => '2026-09-21', 'last_working_date' => null, 'episode_status' => 'Open']);

        return $f;
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, int>
     */
    private function leaveState(array $f): array
    {
        return [
            'requests' => LeaveRequest::query()->where('company_id', $f['company']->id)->count(),
            'movements' => LeavePositionMovement::query()->where('company_id', $f['company']->id)->count(),
            'impacts' => AttendanceLeaveImpact::query()->where('company_id', $f['company']->id)->count(),
            'submitted_audit' => AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_LEAVE_REQUEST_SUBMITTED)->count(),
        ];
    }

    /**
     * @return array{company: Company, user: User, shift: Shift, joiner: Employee, leaver: Employee, rehire: Employee}
     */
    private function rosterFixture(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ROSTER, 'authorized_at' => now()]);
        AttendancePolicy::query()->create(['company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'hybrid', 'punch_selection' => 'first_and_last', 'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'non_working_status_code' => 'W', 'correction_fields' => '']);
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => 'General']);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => '09:00', 'end_time' => '17:30', 'crosses_midnight' => false, 'effective_from' => '2026-01-01']);
        $make = function (string $code, array $episodes) use ($company): Employee {
            $employee = Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => 'Synthetic '.$code]);
            foreach ($episodes as [$joining, $leaving, $status]) {
                EmploymentEpisode::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'joining_date' => $joining, 'last_working_date' => $leaving, 'episode_status' => $status]);
            }

            return $employee;
        };

        return [
            'company' => $company, 'user' => $user, 'shift' => $shift,
            'joiner' => $make('SYN-JOINER', [['2026-09-10', null, 'Open']]),
            'leaver' => $make('SYN-LEAVER', [['2020-01-01', '2026-09-20', 'separated']]),
            'rehire' => $make('SYN-REHIRE', [['2020-01-01', '2026-09-05', 'separated'], ['2026-09-21', null, 'Open']]),
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  list<array{0: Employee, 1: string}>  $rows
     */
    private function entries(array $r, array $rows): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/roster/entries', ['entries' => array_map(fn (array $row): array => ['employee_id' => $row[0]->id, 'work_date' => $row[1], 'kind' => 'shift', 'shift_id' => $r['shift']->id], $rows)]);
    }
}
