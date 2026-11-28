<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Attendance\AttendanceLocks;
use App\Attendance\AttendancePeriodRegistry;
use App\Attendance\PunchWindowDefaultRegistry;
use App\Models\AttendanceDayResult;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\AttendanceWeeklyOffRule;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\PunchRecordingWriter;
use App\Models\ShiftAssignmentCandidate;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-WINDOW-02B-1: effective-dated company-default punch windows (POL-03,
 * B1-B7). Precedence: imported legacy windows, shift-version margins, the
 * company default, then the original fallback. Raw punches and calculated
 * results are never rewritten; nothing is recalculated automatically.
 */
class PunchWindowDefaultTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    /** 1: a shift without margins uses the default; both boundaries are inclusive (B7). */
    public function test_a_shift_without_margins_uses_the_default_with_inclusive_boundaries(): void
    {
        $company = $this->setupCompany('Synthetic Default Boundaries');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $onEdge = $this->employee($company, 'DB-1');
        $outside = $this->employee($company, 'DB-2');
        $this->assign($onEdge, $general);
        $this->assign($outside, $general);
        $this->addDefault()->assertCreated()->assertJsonPath('punch_window_default.opens_at', '07:30:00')->assertJsonPath('punch_window_default.closes_next_day', true);
        $opening = $this->punch($company, $onEdge, '2026-10-05T07:30:00+06:00');
        $closing = $this->punch($company, $onEdge, '2026-10-06T04:00:00+06:00');
        $this->punch($company, $outside, '2026-10-05T07:29:59+06:00');
        $midday = $this->punch($company, $outside, '2026-10-05T12:00:00+06:00');
        $this->punch($company, $outside, '2026-10-06T04:00:01+06:00');

        $edge = $this->calc($onEdge, '2026-10-05');
        $excluded = $this->calc($outside, '2026-10-05');

        $this->assertSame([$opening->id, $closing->id], [$edge['selected_in_event_id'], $edge['selected_out_event_id']]);
        $this->assertSame([$midday->id, null, true], [$excluded['selected_in_event_id'], $excluded['selected_out_event_id'], $excluded['incomplete']]);
        $this->assertSame(5, PunchEvent::query()->where('company_id', $company->id)->count());
    }

    /** 2: Night followed by General, or by a weekly off, keeps the night out punch with no ambiguity. */
    public function test_night_followed_by_general_or_a_weekly_off_keeps_the_night_out_punch(): void
    {
        $company = $this->setupCompany('Synthetic Default Night', 'hybrid');
        AttendanceWeeklyOffRule::query()->create(['company_id' => $company->id, 'weekday' => Carbon::parse('2026-10-08')->dayOfWeek, 'effective_from' => '2026-10-08', 'effective_to' => '2026-10-08']);
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);
        $toGeneral = $this->employee($company, 'DN-1');
        $toWeeklyOff = $this->employee($company, 'DN-2');
        foreach ([$toGeneral, $toWeeklyOff] as $employee) {
            $this->assign($employee, $general);
        }
        $this->rosterShift($company, $toGeneral, $night, '2026-10-05');
        $this->rosterShift($company, $toWeeklyOff, $night, '2026-10-07');
        $this->addDefault()->assertCreated();
        $nightIn = $this->punch($company, $toGeneral, '2026-10-05T19:05:00+06:00');
        $nightOut = $this->punch($company, $toGeneral, '2026-10-06T02:55:00+06:00');
        $dayIn = $this->punch($company, $toGeneral, '2026-10-06T08:05:00+06:00');
        $dayOut = $this->punch($company, $toGeneral, '2026-10-06T17:02:00+06:00');
        $offIn = $this->punch($company, $toWeeklyOff, '2026-10-07T19:05:00+06:00');
        $offOut = $this->punch($company, $toWeeklyOff, '2026-10-08T02:55:00+06:00');

        $nightResult = $this->calc($toGeneral, '2026-10-05');
        $dayResult = $this->calc($toGeneral, '2026-10-06');
        $beforeOff = $this->calc($toWeeklyOff, '2026-10-07');

        $this->assertSame([$nightIn->id, $nightOut->id], [$nightResult['selected_in_event_id'], $nightResult['selected_out_event_id']]);
        $this->assertSame([$dayIn->id, $dayOut->id], [$dayResult['selected_in_event_id'], $dayResult['selected_out_event_id']]);
        $this->assertSame([$offIn->id, $offOut->id], [$beforeOff['selected_in_event_id'], $beforeOff['selected_out_event_id']]);
    }

    /** 3: shift-version margins override the company default. */
    public function test_shift_margins_override_the_default(): void
    {
        $company = $this->setupCompany('Synthetic Default Override');
        $early = $this->shiftViaApi('Early with margins', '06:00', '14:00', false, 30, 60);
        $employee = $this->employee($company, 'DO-1');
        $this->assign($employee, $early);
        $this->addDefault()->assertCreated();
        $this->punch($company, $employee, '2026-10-05T05:20:00+06:00');
        $in = $this->punch($company, $employee, '2026-10-05T05:50:00+06:00');
        $out = $this->punch($company, $employee, '2026-10-05T14:50:00+06:00');
        $this->punch($company, $employee, '2026-10-05T16:00:00+06:00');

        $result = $this->calc($employee, '2026-10-05');

        $this->assertSame([$in->id, $out->id], [$result['selected_in_event_id'], $result['selected_out_event_id']]);
    }

    /** 4: B4 blocks a default that does not cover a shift without margins, and a new uncovered version. */
    public function test_invalid_shift_and_window_combinations_are_blocked(): void
    {
        $early = $this->setupCompany('Synthetic Default Early Block');
        $this->shiftViaApi('Early A', '06:00', '14:00', false, null, null);
        $this->assertStringContainsString('Early A 06:00–14:00 from 2026-01-01', (string) $this->addDefault()->assertUnprocessable()->assertJsonValidationErrors(['opens_at'])->json('errors.opens_at.0'));

        $this->setupCompany('Synthetic Default Late Block');
        $this->shiftViaApi('Long night', '20:00', '06:00', true, null, null);
        $message = $this->addDefault()->assertUnprocessable()->json('errors.opens_at.0');
        $this->assertStringContainsString('Long night', $message);

        $covered = $this->setupCompany('Synthetic Default Version Block');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $this->addDefault()->assertCreated();
        $versions = '/api/attendance/setup/shifts/'.$general.'/versions';
        $this->postJson($versions, $this->version('06:00', '14:00', false, null, null, '2026-11-01'))->assertUnprocessable()->assertJsonValidationErrors(['start_time']);
        $this->postJson($versions, $this->version('06:00', '14:00', false, 60, 60, '2026-11-01'))->assertCreated();

        $this->assertSame(0, AttendancePunchWindowDefault::query()->where('company_id', $early->id)->count());
        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $covered->id)->count());
    }

    /** 5: a successor closes an open predecessor; overlaps are refused by the application and the database. */
    public function test_a_successor_closes_its_predecessor_and_overlaps_are_refused(): void
    {
        $company = $this->setupCompany('Synthetic Default Succession');
        $first = $this->addDefault()->assertCreated()->json('punch_window_default.id');
        $this->addDefault(['opens_at' => '07:00', 'closes_at' => '05:00', 'effective_from' => '2026-10-10'])->assertCreated();

        $this->assertSame('2026-10-09', AttendancePunchWindowDefault::query()->find($first)->effective_to->toDateString());
        $this->assertTrue(AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $first)->where('action_kind', AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ENDED)->exists());
        $this->addDefault(['effective_from' => '2026-10-05'])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->addDefault(['effective_from' => '2026-10-10'])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertRefused(fn () => DB::table('attendance_punch_window_defaults')->insert($this->rawDefault($company, '2026-10-20')), '23P01');
        $this->assertSame(2, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
    }

    /** 6: finalized periods are refused; calculated days need confirmation; stored results are unchanged. */
    public function test_finalized_periods_are_refused_and_calculated_days_need_confirmation(): void
    {
        $company = $this->setupCompany('Synthetic Default Impact');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $employee = $this->employee($company, 'DI-1');
        $this->assign($employee, $general);
        $this->punch($company, $employee, '2026-10-05T08:00:00+06:00');
        $this->punch($company, $employee, '2026-10-05T17:00:00+06:00');
        $stored = $this->calc($employee, '2026-10-05');

        $refused = $this->addDefault()->assertStatus(409)->assertJsonPath('requires_confirmation', true)->assertJsonPath('impact.0.work_date', '2026-10-05');
        // E3: employee details join the impact row without duplicating it; existing fields keep their order.
        $this->assertCount(1, $refused->json('impact'));
        $this->assertSame(['employee_id', 'work_date', 'generation_kind', 'employee_code', 'display_name'], array_keys($refused->json('impact.0')));
        $this->assertSame([$employee->id, 'SYN-DI-1', 'Synthetic DI-1'], [$refused->json('impact.0.employee_id'), $refused->json('impact.0.employee_code'), $refused->json('impact.0.display_name')]);
        $this->assertSame(0, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
        $this->addDefault(['confirm_impact' => true])->assertCreated()->assertJsonPath('impact.0.employee_id', $employee->id);
        $this->assertSame($stored['id'], $this->currentVersionId($employee, '2026-10-05'));

        AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-10-20', 'period_end' => '2026-10-31', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $this->addDefault(['effective_from' => '2026-10-25'])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
    }

    /** 7: B5 through the API: the timezone is locked once attendance is calculated. */
    public function test_the_timezone_cannot_change_through_setup_after_attendance_is_calculated(): void
    {
        $fresh = $this->setupCompany('Synthetic Timezone Free');
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('policy.timezone_locked', false);
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload('Asia/Kolkata'))->assertOk()->assertJsonPath('policy.timezone_locked', false);
        $this->assertSame('Asia/Kolkata', AttendancePolicy::query()->where('company_id', $fresh->id)->value('timezone'));
        // E1: the lock flag is in the snapshot only, never in the policy audit payload.
        $policyAudit = AuditEvent::query()->where('company_id', $fresh->id)->where('subject_kind', AuditEvent::SUBJECT_ATTENDANCE_POLICY)->latest('acted_at')->firstOrFail();
        $this->assertSame(['timezone' => 'Asia/Kolkata'], $policyAudit->new_value);

        $locked = $this->setupCompany('Synthetic Timezone Locked');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $employee = $this->employee($locked, 'TZ-1');
        $this->assign($employee, $general);
        $this->punch($locked, $employee, '2026-10-05T08:00:00+06:00');
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('policy.timezone_locked', false);
        $this->calc($employee, '2026-10-05');
        $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('policy.timezone_locked', true);

        $this->putJson('/api/attendance/setup/policy', $this->policyPayload('Asia/Kolkata'))->assertUnprocessable()->assertJsonValidationErrors(['timezone']);
        $this->putJson('/api/attendance/setup/policy', $this->policyPayload('Asia/Dhaka'))->assertOk();
        $this->assertSame('Asia/Dhaka', AttendancePolicy::query()->where('company_id', $locked->id)->value('timezone'));
    }

    /** 8: the setup grant is required, the company comes from the session, and changes are audited. */
    public function test_defaults_need_the_setup_grant_stay_in_the_active_company_and_are_audited(): void
    {
        $other = Company::query()->create(['company_name' => 'Synthetic Default Other', 'status' => 'Active']);
        $company = $this->setupCompany('Synthetic Default Access');
        $this->addDefault(['company_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $id = $this->addDefault()->assertCreated()->json('punch_window_default.id');

        $this->assertSame($company->id, AttendancePunchWindowDefault::query()->find($id)->company_id);
        $this->assertSame(0, AttendancePunchWindowDefault::query()->where('company_id', $other->id)->count());
        $this->assertTrue(AuditEvent::query()->where('company_id', $company->id)->where('subject_kind', AuditEvent::SUBJECT_PUNCH_WINDOW_DEFAULT)->where('subject_id', $id)->where('action_kind', AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ADDED)->exists());
        $history = $this->getJson('/api/attendance/setup')->assertOk()->assertJsonPath('punch_window_defaults.0.id', $id)->json('punch_window_defaults.0');
        // E2: history rows carry the creator and timestamp; row() and the audit payload do not.
        $this->assertSame('Synthetic Clerk', $history['created_by_name']);
        $this->assertNotNull($history['created_at']);
        $this->assertSame(AttendancePunchWindowDefault::query()->find($id)->created_at->toIso8601String(), $history['created_at']);
        $added = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $id)->where('action_kind', AuditEvent::ACTION_PUNCH_WINDOW_DEFAULT_ADDED)->firstOrFail();
        $this->assertEqualsCanonicalizing(['id', 'opens_at', 'closes_at', 'closes_next_day', 'effective_from', 'effective_to', 'created_by_user_id'], array_keys($added->new_value));

        $this->signInFor($other, false);
        $this->addDefault()->assertForbidden();
        $this->assertSame(0, AttendancePunchWindowDefault::query()->where('company_id', $other->id)->count());
    }

    /** 9: a legacy-mode company keeps its imported windows and cannot add a default. */
    public function test_a_legacy_mode_company_cannot_add_a_default(): void
    {
        $company = $this->setupCompany('Synthetic Default Legacy', 'roster', 'margin_first_and_last');

        $this->addDefault()->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->assertSame(0, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
    }

    /** 10: half-day leave on a day shift under the default (worked portion inside the default window). */
    public function test_half_day_leave_on_a_day_shift_uses_the_default_window(): void
    {
        $f = $this->fixture('Synthetic Default Half Day', '10', 1, ['policy' => ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $this->approvedHalfDay($f, '2026-09-07', 'first_half');
        $this->approvedHalfDay($f, '2026-09-09', 'second_half');
        $operator = $this->leaveOperator($f);
        $this->registryDefault($f['company'], '2026-09-01');
        $this->leavePunch($f, '2026-09-07T12:50:00+06:00');
        $afternoonIn = $this->leavePunch($f, '2026-09-07T13:05:00+06:00');
        $lateOut = $this->leavePunch($f, '2026-09-08T01:30:00+06:00');
        $morningIn = $this->leavePunch($f, '2026-09-09T07:40:00+06:00');
        $splitOut = $this->leavePunch($f, '2026-09-09T13:00:00+06:00');
        $this->leavePunch($f, '2026-09-09T13:20:00+06:00');

        $this->actAs($operator, $f['company']);
        $afternoon = app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-07');
        $morning = app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-09');

        $this->assertSame(['HLV', 'first_half', $afternoonIn->id, $lateOut->id], [$afternoon->status_code, $afternoon->leave_portion, $afternoon->selected_in_event_id, $afternoon->selected_out_event_id]);
        $this->assertSame(['HLV', 'second_half', $morningIn->id, $splitOut->id], [$morning->status_code, $morning->leave_portion, $morning->selected_in_event_id, $morning->selected_out_event_id]);
    }

    /** 11: adding a default holds the exclusive period lock, taken before the company row, before its insert. */
    public function test_adding_a_default_holds_the_exclusive_period_lock_before_writing(): void
    {
        $company = $this->setupCompany('Synthetic Default Lock Order');
        $key = AttendanceLocks::periodKey($company->id);
        config(['database.connections.pgsql_lock_probe' => config('database.connections.pgsql')]);
        $probe = DB::connection('pgsql_lock_probe');
        try {
            $this->assertSame('proedge_new_hrms_test', $probe->selectOne('select current_database() as name')->name);
            $this->assertTrue($this->probeShared($probe, $key), 'Nothing holds the period lock exclusively before the change.');
            $queries = [];
            $atInsert = null;
            DB::listen(function (QueryExecuted $query) use (&$queries, &$atInsert, $probe, $key): void {
                $queries[] = $query->sql;
                if ($atInsert === null && str_starts_with($query->sql, 'insert into "attendance_punch_window_defaults"')) {
                    $atInsert = $this->probeShared($probe, $key);
                }
            });

            $this->addDefault()->assertCreated();

            $this->assertFalse($atInsert, 'The exclusive period lock must be held when the default is written.');
            $exclusive = $this->firstIndex($queries, fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock(') && ! str_contains($sql, 'shared'));
            $companyRow = $this->firstIndex($queries, fn (string $sql): bool => str_contains($sql, 'from "companies"') && str_contains($sql, 'for update'));
            $insert = $this->firstIndex($queries, fn (string $sql): bool => str_starts_with($sql, 'insert into "attendance_punch_window_defaults"'));
            $this->assertNotNull($exclusive);
            $this->assertTrue($exclusive < $companyRow && $companyRow < $insert, 'Lock order must be: exclusive period lock, company row, then the write.');
        } finally {
            DB::purge('pgsql_lock_probe');
        }
    }

    /** 12: closing an open predecessor reports calculated days after the new default ends. */
    public function test_closing_an_open_predecessor_reports_days_after_the_new_default_ends(): void
    {
        $company = $this->setupCompany('Synthetic Default Predecessor Impact');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $employee = $this->employee($company, 'DP-1');
        $this->assign($employee, $general);
        $this->addDefault()->assertCreated();
        $this->punch($company, $employee, '2026-10-20T08:00:00+06:00');
        $this->punch($company, $employee, '2026-10-20T17:00:00+06:00');
        $this->calc($employee, '2026-10-20');

        $impact = $this->addDefault(['opens_at' => '07:00', 'closes_at' => '05:00', 'effective_from' => '2026-10-05', 'effective_to' => '2026-10-10'])
            ->assertStatus(409)
            ->json('impact');

        $this->assertSame(['2026-10-20'], array_column($impact, 'work_date'));
        $this->assertNull(AttendancePunchWindowDefault::query()->where('company_id', $company->id)->value('effective_to'));
    }

    /** 13: the database keeps defaults immutable except for ending them earlier, and never deletes them. */
    public function test_the_database_guards_default_rows(): void
    {
        $company = $this->setupCompany('Synthetic Default Guard');
        $id = $this->addDefault(['effective_to' => '2026-10-31'])->assertCreated()->json('punch_window_default.id');
        $rows = fn () => DB::table('attendance_punch_window_defaults')->where('id', $id);

        $this->assertRefused(fn () => $rows()->delete(), '55000');
        $this->assertRefused(fn () => $rows()->update(['opens_at' => '06:00:00']), '55000');
        $this->assertRefused(fn () => $rows()->update(['effective_to' => '2026-11-30']), '55000');
        $this->assertRefused(fn () => $rows()->update(['effective_to' => null]), '55000');
        $rows()->update(['effective_to' => '2026-10-20']);

        $this->assertSame('2026-10-20', Carbon::parse($rows()->value('effective_to'))->toDateString());
        $this->assertSame('07:30:00', $rows()->value('opens_at'));
        $this->assertSame(1, AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count());
    }

    /** 14: the database refuses a raw timezone change once attendance is calculated. */
    public function test_the_database_refuses_a_raw_timezone_change_after_attendance_is_calculated(): void
    {
        $free = $this->setupCompany('Synthetic Raw Timezone Free');
        DB::table('attendance_policies')->where('company_id', $free->id)->update(['timezone' => 'Asia/Kolkata']);
        $this->assertSame('Asia/Kolkata', AttendancePolicy::query()->where('company_id', $free->id)->value('timezone'));

        $locked = $this->setupCompany('Synthetic Raw Timezone Locked');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $employee = $this->employee($locked, 'RT-1');
        $this->assign($employee, $general);
        $this->punch($locked, $employee, '2026-10-05T08:00:00+06:00');
        $this->calc($employee, '2026-10-05');
        $policy = fn () => DB::table('attendance_policies')->where('company_id', $locked->id);

        $this->assertRefused(fn () => $policy()->update(['timezone' => 'Asia/Kolkata']), '55000');
        $policy()->update(['timezone' => 'Asia/Dhaka', 'grace_seconds' => 60]);

        $this->assertSame(['Asia/Dhaka', 60], [$policy()->value('timezone'), (int) $policy()->value('grace_seconds')]);
    }

    /** 15: an early shift is configured safely: margins first, then the default. */
    public function test_an_early_shift_needs_margins_before_the_default_is_added(): void
    {
        $company = $this->setupCompany('Synthetic Default Early Order');
        $shiftA = $this->shiftViaApi('Early A', '06:00', '14:00', false, null, null);
        $employee = $this->employee($company, 'EO-1');
        $this->assign($employee, $shiftA);

        $this->assertStringContainsString('Early A', $this->addDefault(['effective_from' => '2026-10-05'])->assertUnprocessable()->json('errors.opens_at.0'));
        $this->postJson('/api/attendance/setup/shifts/'.$shiftA.'/versions', $this->version('06:00', '14:00', false, 60, 120, '2026-10-05'))->assertCreated();
        $this->addDefault(['effective_from' => '2026-10-05'])->assertCreated()->assertJsonPath('warnings', []);
        $in = $this->punch($company, $employee, '2026-10-06T05:50:00+06:00');
        $out = $this->punch($company, $employee, '2026-10-06T14:10:00+06:00');

        $result = $this->calc($employee, '2026-10-06');

        $this->assertSame([$in->id, $out->id], [$result['selected_in_event_id'], $result['selected_out_event_id']]);
    }

    /** 16: overnight half-day leave under the default: an 18:50 arrival counts; leave-side punches do not. */
    public function test_overnight_half_day_leave_uses_the_default_window(): void
    {
        $f = $this->fixture('Synthetic Default Night Half', '10', 1, ['start' => '19:00', 'end' => '03:00', 'crosses_midnight' => true, 'split' => 240, 'policy' => ['grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0]]);
        $this->approvedHalfDay($f, '2026-09-07', 'second_half');
        $this->approvedHalfDay($f, '2026-09-08', 'first_half');
        $operator = $this->leaveOperator($f);
        $this->registryDefault($f['company'], '2026-09-01');
        $earlyIn = $this->leavePunch($f, '2026-09-07T18:50:00+06:00');
        $beforeSplit = $this->leavePunch($f, '2026-09-07T22:58:00+06:00');
        $this->leavePunch($f, '2026-09-07T23:20:00+06:00');
        $this->leavePunch($f, '2026-09-08T22:50:00+06:00');
        $afterSplit = $this->leavePunch($f, '2026-09-08T23:05:00+06:00');
        $lateOut = $this->leavePunch($f, '2026-09-09T03:40:00+06:00');

        $this->actAs($operator, $f['company']);
        $firstHalfWorked = app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-07');
        $secondHalfWorked = app(AttendanceDayProcessor::class)->calculate($f['company']->id, $f['employee']->id, '2026-09-08');

        $this->assertSame(['second_half', $earlyIn->id, $beforeSplit->id], [$firstHalfWorked->leave_portion, $firstHalfWorked->selected_in_event_id, $firstHalfWorked->selected_out_event_id]);
        $this->assertSame(['first_half', $afterSplit->id, $lateOut->id], [$secondHalfWorked->leave_portion, $secondHalfWorked->selected_in_event_id, $secondHalfWorked->selected_out_event_id]);
    }

    /** 17: freshness blocks finalization after a default changes a calculated outcome, until recalculation. */
    public function test_freshness_blocks_finalization_after_a_default_changes_an_outcome(): void
    {
        $company = $this->setupCompany('Synthetic Default Freshness');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $employee = $this->employee($company, 'DF-1');
        $this->assign($employee, $general);
        $this->punch($company, $employee, '2026-10-05T08:00:00+06:00');
        $dayOut = $this->punch($company, $employee, '2026-10-05T17:00:00+06:00');
        $nightOut = $this->punch($company, $employee, '2026-10-06T01:30:00+06:00');
        $stored = $this->calc($employee, '2026-10-05');
        $this->assertSame($dayOut->id, $stored['selected_out_event_id']);
        $period = AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-10-05', 'period_end' => '2026-10-05', 'period_state' => 'open']);

        $this->addDefault(['confirm_impact' => true])->assertCreated();
        $this->assertSame($stored['id'], $this->currentVersionId($employee, '2026-10-05'));
        try {
            app(AttendancePeriodRegistry::class)->finalize($company->id, $period->id);
            $this->fail('A stale day must block finalization.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('out of date', implode(' ', $exception->validator->errors()->all()));
        }
        $this->assertSame('open', $period->fresh()->period_state);

        $recalculated = app(AttendanceDayProcessor::class)->calculate($company->id, $employee->id, '2026-10-05', $stored['id']);
        $this->assertSame($nightOut->id, $recalculated->selected_out_event_id);
        app(AttendancePeriodRegistry::class)->finalize($company->id, $period->id);
        $this->assertSame('finalized', $period->fresh()->period_state);
    }

    private function setupCompany(string $name, string $winner = 'default', string $selection = 'first_and_last'): Company
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        PunchRecordingWriter::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'authorized_at' => now()]);
        foreach ([AttendancePayrollActionGrant::MANAGE_ATTENDANCE_SETUP, AttendancePayrollActionGrant::MANAGE_ROSTER] as $action) {
            AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
        }
        AttendancePolicy::query()->create([
            'company_id' => $company->id,
            'timezone' => 'Asia/Dhaka',
            'shift_winner' => $winner,
            'punch_selection' => $selection,
            'grace_seconds' => 0,
            'late_measured_from' => 'shift_start',
            'early_threshold_seconds' => 0,
            'present_status_code' => 'P',
            'incomplete_status_code' => 'A',
            'correction_fields' => '',
        ] + ($selection === 'margin_first_and_last' ? ['working_day_code' => 'W', 'non_working_day_code' => 'H', 'non_working_status_code' => 'H', 'non_working_attended_status_code' => 'HP'] : []));

        return $company;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function addDefault(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attendance/setup/punch-window-defaults', $overrides + [
            'opens_at' => '07:30',
            'closes_at' => '04:00',
            'closes_next_day' => true,
            'effective_from' => '2026-10-01',
        ]);
    }

    private function registryDefault(Company $company, string $from): void
    {
        app(PunchWindowDefaultRegistry::class)->add($company->id, ['opens_at' => '07:30', 'closes_at' => '04:00', 'closes_next_day' => true, 'effective_from' => $from], true);
    }

    private function shiftViaApi(string $name, string $start, string $end, bool $crosses, ?int $before, ?int $after): string
    {
        $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => $name])->assertCreated()->json('shifts'))->firstWhere('name', $name)['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', $this->version($start, $end, $crosses, $before, $after))->assertCreated();

        return $shiftId;
    }

    /**
     * @return array<string, mixed>
     */
    private function version(string $start, string $end, bool $crosses, ?int $before, ?int $after, string $from = '2026-01-01'): array
    {
        return ['start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => $from, 'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after];
    }

    private function assign(Employee $employee, string $shiftId): void
    {
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $shiftId, 'effective_from' => '2026-01-01'])->assertCreated();
    }

    private function rosterShift(Company $company, Employee $employee, string $shiftId, string $workDate): void
    {
        ShiftAssignmentCandidate::query()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'shift_id' => $shiftId, 'candidate_kind' => 'roster', 'roster_work_date' => $workDate, 'roster_entry_kind' => 'shift', 'roster_state' => 'published', 'published_by_user_id' => auth()->id(), 'published_at' => now()]);
    }

    private function punch(Company $company, Employee $employee, string $eventAt): PunchEvent
    {
        return app(PunchRecordingRegistry::class)->record($company->id, [
            'employee_id' => $employee->id,
            'identity_value' => $employee->employee_code,
            'source_name' => 'synthetic default window test',
            'event_at' => $eventAt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function calc(Employee $employee, string $workDate): array
    {
        return collect($this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => $workDate])->assertCreated()->json('versions'))->last();
    }

    private function currentVersionId(Employee $employee, string $workDate): ?string
    {
        return AttendanceDayResult::query()->where('employee_id', $employee->id)->whereDate('work_date', $workDate)->value('current_version_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function policyPayload(string $timezone): array
    {
        return ['timezone' => $timezone, 'grace_seconds' => 0, 'late_measured_from' => 'shift_start', 'early_threshold_seconds' => 0, 'present_status_code' => 'P', 'incomplete_status_code' => 'A'];
    }

    /**
     * @return array<string, mixed>
     */
    private function rawDefault(Company $company, string $from): array
    {
        return ['id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id, 'opens_at' => '08:00:00', 'closes_at' => '06:00:00', 'closes_next_day' => true, 'effective_from' => $from, 'effective_to' => null, 'created_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()];
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function approvedHalfDay(array $f, string $date, string $portion): string
    {
        $this->actAs($f['employee_user'], $f['company']);
        $leaveId = $this->submit($f, ['start_date' => $date, 'end_date' => $date, 'day_portion' => $portion])->assertCreated()->json('id');
        $this->actAs($f['approver1'], $f['company']);
        $this->decide($leaveId, 'approved')->assertOk()->assertJsonPath('state', 'approved');

        return $leaveId;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function leaveOperator(array $f): \App\Models\User
    {
        $operator = $this->member($f['company']);
        PunchRecordingWriter::query()->insert(['user_id' => $operator->id, 'company_id' => $f['company']->id, 'authorized_at' => now()]);

        return $operator;
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function leavePunch(array $f, string $eventAt): PunchEvent
    {
        return $this->punch($f['company'], $f['employee'], $eventAt);
    }

    private function probeShared(\Illuminate\Database\Connection $probe, string $key): bool
    {
        $got = (bool) $probe->selectOne('select pg_try_advisory_lock_shared(hashtext(?)::bigint) as got', [$key])->got;
        if ($got) {
            $probe->select('select pg_advisory_unlock_shared(hashtext(?)::bigint)', [$key]);
        }

        return $got;
    }

    /**
     * @param  list<string>  $queries
     */
    private function firstIndex(array $queries, callable $match): ?int
    {
        foreach ($queries as $index => $sql) {
            if ($match($sql)) {
                return $index;
            }
        }

        return null;
    }
}
