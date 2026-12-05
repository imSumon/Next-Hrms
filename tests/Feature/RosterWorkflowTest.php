<?php

namespace Tests\Feature;

use App\Models\AttendanceDayResultVersion;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\RosterMonth;
use App\Models\Shift;
use App\Models\ShiftAssignmentCandidate;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-ROSTER-01 Slice B on synthetic data: draft and published roster entries,
 * schedule resolution, month locks, the monthly view and My Roster.
 */
class RosterWorkflowTest extends EmployeeDatabaseTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_drafts_never_drive_attendance_and_published_entries_follow_the_shift_rule(): void
    {
        $setup = $this->company('Synthetic Roster Resolve', 'hybrid');
        $employee = $this->employee($setup, 'RS-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        $late = $this->shift($setup, 'Late', '11:00', '20:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);
        foreach (['2026-09-02T11:05:00+06:00', '2026-09-02T20:00:00+06:00'] as $at) {
            $this->punch($setup, $employee, $at);
        }

        $entry = $this->saveEntry($employee, '2026-09-02', $late)->json('saved.0.id');
        $draft = $this->calculate($employee, '2026-09-02');
        $this->assertSame($this->versionOf($general), $draft['shift_version_id']);

        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$entry], 'confirm_impact' => true])->assertOk()->assertJsonPath('published.0.roster_state', 'published');
        $published = $this->calculate($employee, '2026-09-02', 201);
        $this->assertSame($this->versionOf($late), $published['shift_version_id']);
        $this->assertSame(300, $published['late_seconds']);

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['shift_winner' => 'roster']);
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-09-03'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.shift_winner.0', 'No published roster entry exists for this employee and date.');

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['shift_winner' => 'default']);
        $this->assertSame($this->versionOf($general), $this->calculate($employee, '2026-09-02', 201)['shift_version_id']);
    }

    public function test_a_published_day_off_is_a_non_working_day(): void
    {
        $setup = $this->company('Synthetic Roster Off', 'hybrid');
        AttendancePolicy::query()->where('company_id', $setup->id)->update(['non_working_status_code' => 'O', 'non_working_attended_status_code' => 'OW']);
        $employee = $this->employee($setup, 'RF-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);
        $off = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $employee->id, 'work_date' => '2026-09-04', 'kind' => 'off'],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-05', 'kind' => 'off'],
        ]])->assertCreated()->json('saved');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => collect($off)->pluck('id')->all()])->assertOk();
        $this->punch($setup, $employee, '2026-09-05T10:00:00+06:00');

        $rest = $this->calculate($employee, '2026-09-04');
        $worked = $this->calculate($employee, '2026-09-05');

        $this->assertSame(['O', false, null, null], [$rest['status_code'], $rest['incomplete'], $rest['late_seconds'], $rest['early_seconds']]);
        $this->assertSame('OW', $worked['status_code']);
        $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => '2026-09-06', 'kind' => 'off', 'shift_id' => $general->id]]])->assertUnprocessable();
    }

    public function test_a_published_roster_entry_cannot_be_overwritten_by_a_later_draft_save(): void
    {
        $setup = $this->company('Synthetic Roster Immutable', 'hybrid');
        $employee = $this->employee($setup, 'RI-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        $draft = $this->saveEntry($employee, '2026-09-02', $general);
        $entryId = $draft->json('saved.0.id');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$entryId], 'confirm_impact' => true])->assertOk();

        $overwriteShift = $this->shift($setup, 'Late', '11:00', '20:00', false);
        $overwrite = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $employee->id, 'work_date' => '2026-09-02', 'kind' => 'shift', 'shift_id' => $overwriteShift->id],
        ]])->assertOk();

        $this->assertSame([], $overwrite->json('saved'));
        $this->assertSame('2026-09-02', $overwrite->json('skipped.0.work_date'));
        $this->assertSame('A published entry already exists for this date. Published entries are not revised here.', $overwrite->json('skipped.0.reason'));

        $published = ShiftAssignmentCandidate::query()
            ->where('company_id', $setup->id)
            ->where('employee_id', $employee->id)
            ->where('candidate_kind', 'roster')
            ->whereDate('roster_work_date', '2026-09-02')
            ->first();
        $this->assertNotNull($published);
        $this->assertSame($entryId, $published->id);
        $this->assertSame('published', $published->roster_state);
        $this->assertSame($general->id, $published->shift_id);

        $this->assertSame(1, ShiftAssignmentCandidate::query()
            ->where('company_id', $setup->id)
            ->where('employee_id', $employee->id)
            ->where('candidate_kind', 'roster')
            ->whereDate('roster_work_date', '2026-09-02')
            ->count());
    }

    public function test_publishing_validates_versions_and_adjacent_shift_conflicts_and_keeps_imported_rows(): void
    {
        $setup = $this->company('Synthetic Roster Publish', 'hybrid');
        $employee = $this->employee($setup, 'RP-1');
        $night = $this->shift($setup, 'Night', '22:00', '06:00', true);
        $early = $this->shift($setup, 'Early', '05:00', '13:00', false);
        $future = Shift::query()->create(['company_id' => $setup->id, 'name' => 'Unversioned']);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $night->id, 'candidate_kind' => 'roster', 'roster_work_date' => '2026-09-01']);

        $saved = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $employee->id, 'work_date' => '2026-09-01', 'kind' => 'shift', 'shift_id' => $early->id],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-10', 'kind' => 'shift', 'shift_id' => $night->id],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-11', 'kind' => 'shift', 'shift_id' => $early->id],
            ['employee_id' => $employee->id, 'work_date' => '2026-09-12', 'kind' => 'shift', 'shift_id' => $future->id],
        ]])->assertCreated();
        $this->assertSame('2026-09-01', $saved->json('skipped.0.work_date'));
        $this->assertStringContainsString('imported roster entry', $saved->json('skipped.0.reason'));
        $ids = collect($saved->json('saved'))->keyBy('work_date');

        $result = $this->postJson('/api/roster/entries/publish', ['entry_ids' => $ids->pluck('id')->all()])->assertOk();
        $reasons = collect($result->json('skipped'))->pluck('reason', 'entry_id');
        $this->assertStringContainsString('overlaps the scheduled shift on 2026-09-11', $reasons[$ids['2026-09-10']['id']]);
        $this->assertStringContainsString('overlaps the scheduled shift on 2026-09-10', $reasons[$ids['2026-09-11']['id']]);
        $this->assertStringContainsString('no version in force', $reasons[$ids['2026-09-12']['id']]);
        $this->assertSame([], $result->json('published'));

        $legacy = ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->whereDate('roster_work_date', '2026-09-01')->sole();
        $this->assertNull($legacy->roster_state);
        $this->assertSame($night->id, $legacy->shift_id);
        $this->assertSame(0, ShiftAssignmentCandidate::query()->where('employee_id', $employee->id)->where('roster_state', 'published')->count());
    }

    public function test_locked_months_and_finalized_periods_refuse_changes_and_reopening_needs_a_reason(): void
    {
        $setup = $this->company('Synthetic Roster Lock', 'hybrid');
        $user = auth()->user();
        $employee = $this->employee($setup, 'RL-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        $draft = $this->saveEntry($employee, '2026-10-05', $general)->json('saved.0.id');

        $this->postJson('/api/roster/months/2026-10/lock')->assertUnprocessable()->assertJsonValidationErrors(['month']);
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$draft]])->assertOk();
        $this->postJson('/api/roster/months/2026-10/lock')->assertOk()->assertJsonPath('lock_state', 'locked');
        $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => '2026-10-06', 'kind' => 'shift', 'shift_id' => $general->id]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entries']);
        $this->postJson('/api/roster/months/2026-10/reopen', ['reason' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson('/api/roster/months/2026-10/reopen', ['reason' => 'Synthetic correction'])->assertOk()->assertJsonPath('lock_state', 'open');
        $this->assertSame('Synthetic correction', RosterMonth::query()->where('company_id', $setup->id)->value('reopen_reason'));

        AttendancePeriod::query()->create(['company_id' => $setup->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'period_state' => 'finalized', 'finalized_by_user_id' => $user->id, 'finalized_at' => now()]);
        $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => '2026-08-20', 'kind' => 'shift', 'shift_id' => $general->id]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entries']);

        $actions = AuditEvent::query()->where('company_id', $setup->id)->pluck('action_kind')->countBy()->all();
        $this->assertSame(1, $actions[AuditEvent::ACTION_ROSTER_ENTRY_SAVED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_ROSTER_ENTRY_PUBLISHED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_ROSTER_MONTH_LOCKED] ?? 0);
        $this->assertSame(1, $actions[AuditEvent::ACTION_ROSTER_MONTH_REOPENED] ?? 0);
    }

    public function test_publishing_over_calculated_days_needs_confirmation_and_does_not_recalculate(): void
    {
        $setup = $this->company('Synthetic Roster Impact', 'hybrid');
        $employee = $this->employee($setup, 'RM-1');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        $late = $this->shift($setup, 'Late', '11:00', '20:00', false);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $employee->id, 'shift_id' => $general->id, 'candidate_kind' => 'default']);
        $this->punch($setup, $employee, '2026-09-02T09:00:00+06:00');
        $this->calculate($employee, '2026-09-02');
        $entry = $this->saveEntry($employee, '2026-09-02', $late)->json('saved.0.id');

        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$entry]])->assertStatus(409)->assertJsonPath('impact.0.work_date', '2026-09-02');
        $this->assertSame('draft', ShiftAssignmentCandidate::query()->find($entry)->roster_state);
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => [$entry], 'confirm_impact' => true])->assertOk();
        $this->assertSame([$this->versionOf($general)], AttendanceDayResultVersion::query()->where('employee_id', $employee->id)->pluck('shift_version_id')->all());

        $this->postJson('/api/roster/entries/'.$entry.'/discard')->assertUnprocessable();
    }

    public function test_the_monthly_view_filters_by_department_and_paginates(): void
    {
        $setup = $this->company('Synthetic Roster Month', 'hybrid');
        $floor = Department::query()->create(['company_id' => $setup->id, 'name' => 'Synthetic Floor', 'status' => 'Active']);
        $desk = Department::query()->create(['company_id' => $setup->id, 'name' => 'Synthetic Desk', 'status' => 'Active']);
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        foreach (range(1, 27) as $index) {
            $this->employee($setup, sprintf('RV-%02d', $index), $index <= 26 ? $floor->id : $desk->id);
        }
        $deskEmployee = Employee::query()->where('company_id', $setup->id)->where('department_id', $desk->id)->sole();
        $this->saveEntry($deskEmployee, '2026-09-15', $general);

        $first = $this->getJson('/api/roster/months/2026-09?department_id='.$floor->id)->assertOk();
        $second = $this->getJson('/api/roster/months/2026-09?department_id='.$floor->id.'&page=2')->assertOk();
        $deskView = $this->getJson('/api/roster/months/2026-09?department_id='.$desk->id)->assertOk();

        $this->assertCount(30, $first->json('days'));
        $this->assertSame([26, 25, 2], [$first->json('employees.total'), count($first->json('employees.data')), $first->json('employees.last_page')]);
        $this->assertCount(1, $second->json('employees.data'));
        $this->assertSame(['drafts' => 0, 'published' => 0, 'imported' => 0], $first->json('totals'));
        $this->assertSame('draft', $deskView->json('employees.data.0.entries.2026-09-15.roster_state'));
        $this->assertSame(['drafts' => 1, 'published' => 0, 'imported' => 0], $deskView->json('totals'));
        $this->getJson('/api/roster/months/2026-13')->assertUnprocessable();
    }

    public function test_employees_see_only_their_own_published_roster_within_the_company_visibility_rule(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-15T10:00:00+06:00'));
        $setup = $this->company('Synthetic Roster Self', 'hybrid');
        $own = $this->employee($setup, 'RE-1');
        $peer = $this->employee($setup, 'RE-2');
        $general = $this->shift($setup, 'General', '09:00', '18:00', false);
        $entries = $this->postJson('/api/roster/entries', ['entries' => [
            ['employee_id' => $own->id, 'work_date' => '2026-09-10', 'kind' => 'shift', 'shift_id' => $general->id],
            ['employee_id' => $own->id, 'work_date' => '2026-09-20', 'kind' => 'shift', 'shift_id' => $general->id],
            ['employee_id' => $own->id, 'work_date' => '2026-10-05', 'kind' => 'off'],
            ['employee_id' => $peer->id, 'work_date' => '2026-09-10', 'kind' => 'shift', 'shift_id' => $general->id],
        ]])->json('saved');
        $this->postJson('/api/roster/entries/publish', ['entry_ids' => collect($entries)->pluck('id')->all()])->assertOk();
        $this->saveEntry($own, '2026-09-11', $general);
        ShiftAssignmentCandidate::query()->create(['company_id' => $setup->id, 'employee_id' => $own->id, 'shift_id' => $general->id, 'candidate_kind' => 'roster', 'roster_work_date' => '2026-09-12']);

        $employeeUser = $this->signInFor($setup, false);
        $this->getJson('/api/my-roster?month=2026-09')->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        CompanyMembership::query()->where('user_id', $employeeUser->id)->where('company_id', $setup->id)->update(['employee_id' => $own->id]);

        $september = $this->getJson('/api/my-roster?month=2026-09')->assertOk();
        $this->assertSame(['2026-09-10'], collect($september->json('entries'))->pluck('work_date')->all());
        $this->assertSame(['09:00', '18:00'], [$september->json('entries.0.start_time'), $september->json('entries.0.end_time')]);
        $this->getJson('/api/my-roster?month=2026-10')->assertUnprocessable()->assertJsonValidationErrors(['month']);

        AttendancePolicy::query()->where('company_id', $setup->id)->update(['employee_future_roster_visible' => true]);
        $this->assertSame(['2026-09-10', '2026-09-20'], collect($this->getJson('/api/my-roster?month=2026-09')->assertOk()->json('entries'))->pluck('work_date')->all());
        $october = $this->getJson('/api/my-roster?month=2026-10')->assertOk();
        $this->assertSame([['2026-10-05', 'off']], collect($october->json('entries'))->map(fn (array $row): array => [$row['work_date'], $row['kind']])->all());

        $other = Company::query()->create(['company_name' => 'Synthetic Roster Self Other', 'status' => 'Active']);
        CompanyMembership::query()->create(['user_id' => $employeeUser->id, 'company_id' => $other->id, 'status' => 'active']);
        session([CompanyContext::SESSION_KEY => $other->id]);
        $this->getJson('/api/my-roster?month=2026-09')->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->getJson('/api/roster/months/2026-09')->assertForbidden();
    }

    private function company(string $name, string $shiftWinner): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ROSTER, 'authorized_at' => now()]);
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => $shiftWinner,
            'punch_selection' => 'first_and_last',
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ]);

        return $company;
    }

    private function shift(Company $company, string $name, string $start, string $end, bool $crosses): Shift
    {
        $shift = Shift::query()->create(['company_id' => $company->id, 'name' => $name]);
        ShiftVersion::query()->create(['company_id' => $company->id, 'shift_id' => $shift->id, 'start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01']);

        return $shift;
    }

    private function versionOf(Shift $shift): string
    {
        return ShiftVersion::query()->where('shift_id', $shift->id)->value('id');
    }

    private function saveEntry(Employee $employee, string $date, Shift $shift): TestResponse
    {
        return $this->postJson('/api/roster/entries', ['entries' => [['employee_id' => $employee->id, 'work_date' => $date, 'kind' => 'shift', 'shift_id' => $shift->id]]])->assertCreated();
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic roster test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calculate(Employee $employee, string $workDate, int $status = 201): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertStatus($status)->json('versions'))->last();
    }

    private function employee(Company $company, string $code, ?string $departmentId = null): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code, 'department_id' => $departmentId]));
    }
}
