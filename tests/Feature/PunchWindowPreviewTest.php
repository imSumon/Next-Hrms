<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AttendancePunchWindowDefault;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PunchRecordingWriter;
use App\Models\ShiftVersion;
use App\Punch\PunchRecordingRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * ATT-WINDOW-02B-2: read-only Attendance Punch Time Range preview. Ranges come
 * from ShiftWindow::bounds, overlaps are potential (WINDOW_OVERLAP) without
 * punch evidence, missing neighbours are reported, and nothing is written.
 */
class PunchWindowPreviewTest extends EmployeeDatabaseTestCase
{
    public function test_a_general_shift_under_the_saved_default_passes_with_a_complete_adjacent_check(): void
    {
        $this->setupCompany('Synthetic Preview General');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $this->addDefault()->assertCreated();

        $body = $this->preview(['shift_id' => $general, 'previous_shift_id' => $general, 'next_shift_id' => $general])->assertOk()->json();

        $this->assertSame(['2026-11-16T07:30:00+06:00', '2026-11-17T04:00:00+06:00', 'company_default', '2026-10-01', true], [
            $body['attendance_punch_time_range']['accept_punches_from'],
            $body['attendance_punch_time_range']['accept_punches_until'],
            $body['attendance_punch_time_range']['source'],
            $body['attendance_punch_time_range']['applicable_from_date'],
            $body['attendance_punch_time_range']['boundaries_inclusive'],
        ]);
        $this->assertSame(['PASS', 'complete'], [$body['verdict'], $body['adjacent_check']]);
        $this->assertSame(['UNCOVERED_GAP', 'UNCOVERED_GAP'], array_column($body['findings'], 'code'));
        $this->assertSame(['not_needed', 'checked', 'checked', 'not_needed'], array_column($body['neighbours'], 'status'));
    }

    /**
     * GAP-P1-PW-01: a legacy window 06:00 -> 05:50 next morning previews with a
     * LONG_AFTER_WINDOW note (shift-start attribution, ambiguity refused); the
     * next date's same-shift range opens at 06:00 so they do not overlap; a
     * company shift that can open on the next day requires the d+2 neighbour.
     */
    public function test_a_long_after_window_is_explained_and_requires_the_d_plus_2_neighbour_only_when_reachable(): void
    {
        $this->setupCompany('Synthetic Preview Long Window');
        $general = $this->shiftViaApi('General legacy', '08:00', '17:00', false, 120, 770);

        $alone = $this->preview(['shift_id' => $general, 'previous_shift_id' => $general, 'next_shift_id' => $general])->assertOk()->json();
        $this->shiftViaApi('Early long', '01:00', '02:00', false, 1200, 0);
        $reachable = $this->preview(['shift_id' => $general, 'previous_shift_id' => $general, 'next_shift_id' => $general])->assertOk()->json();

        $this->assertSame('2026-11-17T05:50:00+06:00', $alone['attendance_punch_time_range']['accept_punches_until']);
        $note = collect($alone['findings'])->firstWhere('code', 'LONG_AFTER_WINDOW');
        $this->assertSame('info', $note['severity']);
        $this->assertStringContainsString('2026-11-16', $note['message']);
        $this->assertNotContains('WINDOW_OVERLAP', array_column($alone['findings'], 'code'));
        $this->assertSame(['complete', 'not_needed'], [$alone['adjacent_check'], $alone['neighbours'][3]['status']]);
        $this->assertSame('not_provided', $reachable['neighbours'][3]['status']);
    }

    public function test_missing_neighbours_are_marked_not_provided_and_not_reported_as_checked(): void
    {
        $this->setupCompany('Synthetic Preview Missing Neighbours');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $this->addDefault()->assertCreated();

        $none = $this->preview(['shift_id' => $general])->assertOk()->json();
        $partial = $this->preview(['shift_id' => $general, 'previous_shift_id' => $general])->assertOk()->json();
        $wide = $this->preview(['shift_id' => $general, 'previous_shift_id' => $general, 'next_shift_id' => $general, 'proposed_shift_specific_punch_time' => ['minutes_before_start' => 600, 'minutes_after_end' => 0, 'applicable_from_date' => '2026-11-01']])->assertOk()->json();

        $this->assertSame(['not_checked', ['not_needed', 'not_provided', 'not_provided', 'not_needed']], [$none['adjacent_check'], array_column($none['neighbours'], 'status')]);
        $this->assertContains('NEIGHBOURS_NOT_PROVIDED', array_column($none['findings'], 'code'));
        $this->assertNotContains('WINDOW_OVERLAP', array_column($none['findings'], 'code'));
        $this->assertSame('partial', $partial['adjacent_check']);
        $this->assertSame(['partial', 'not_provided'], [$wide['adjacent_check'], $wide['neighbours'][0]['status']]);
        $this->assertStringContainsString('2026-11-14', collect($wide['findings'])->firstWhere('code', 'NEIGHBOURS_NOT_PROVIDED')['message']);
    }

    public function test_night_then_general_reports_a_potential_window_overlap_only_without_a_default(): void
    {
        $this->setupCompany('Synthetic Preview Overlap');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $night = $this->shiftViaApi('Night', '19:00', '03:00', true, null, null);

        $without = $this->preview(['shift_id' => $night, 'previous_shift_id' => $general, 'next_shift_id' => $general])->assertOk()->json();
        $this->addDefault()->assertCreated();
        $with = $this->preview(['shift_id' => $night, 'previous_shift_id' => $general, 'next_shift_id' => $general])->assertOk()->json();

        $overlap = collect($without['findings'])->firstWhere('code', 'WINDOW_OVERLAP');
        $this->assertSame(['WARNING', 'shift_hours_only', 'warning'], [$without['verdict'], $without['attendance_punch_time_range']['source'], $overlap['severity']]);
        $this->assertStringContainsString('17 Nov 00:00 to 17 Nov 03:00', $overlap['message']);
        $this->assertStringContainsString('would be ambiguous', $overlap['message']);
        $this->assertTrue($without['neighbours'][2]['window_overlap']);
        $this->assertSame(['PASS', '2026-11-17T04:00:00+06:00'], [$with['verdict'], $with['attendance_punch_time_range']['accept_punches_until']]);
        $this->assertNotContains('WINDOW_OVERLAP', array_column($with['findings'], 'code'));
    }

    public function test_an_early_shift_conflicts_until_a_shift_specific_punch_time_is_proposed(): void
    {
        $company = $this->setupCompany('Synthetic Preview Early');
        $early = $this->shiftViaApi('Early A', '06:00', '14:00', false, null, null);
        $proposedDefault = ['accept_punches_from' => '07:30', 'accept_punches_until' => '04:00', 'until_next_day' => true, 'applicable_from_date' => '2026-11-01'];

        $conflict = $this->preview(['shift_id' => $early, 'proposed_company_default' => $proposedDefault])->assertOk()->json();
        $resolved = $this->preview(['shift_id' => $early, 'proposed_company_default' => $proposedDefault, 'proposed_shift_specific_punch_time' => ['minutes_before_start' => 60, 'minutes_after_end' => 120, 'applicable_from_date' => '2026-11-01']])->assertOk()->json();

        $this->assertSame('CONFLICT', $conflict['verdict']);
        $this->assertContains('SHIFT_STARTS_BEFORE_RANGE', array_column($conflict['findings'], 'code'));
        $this->assertStringContainsString('Early A', collect($conflict['findings'])->firstWhere('code', 'UNCOVERED_SHIFTS')['message']);
        $this->assertSame(['PASS', 'shift_specific_punch_time', '2026-11-16T05:00:00+06:00', '2026-11-16T16:00:00+06:00'], [
            $resolved['verdict'], $resolved['attendance_punch_time_range']['source'], $resolved['attendance_punch_time_range']['accept_punches_from'], $resolved['attendance_punch_time_range']['accept_punches_until'],
        ]);

        $employee = $this->employee($company, 'PE-1');
        $this->assign($employee, $early);
        $this->punch($company, $employee, '2026-11-05T06:00:00+06:00');
        $this->postJson('/api/attendance/day-results', ['employee_id' => $employee->id, 'work_date' => '2026-11-05'])->assertCreated();
        $tooEarly = $this->preview(['shift_id' => $early, 'proposed_shift_specific_punch_time' => ['minutes_before_start' => 60, 'minutes_after_end' => 120, 'applicable_from_date' => '2026-11-03']])->assertOk()->json();
        $this->assertStringContainsString('2026-11-05', collect($tooEarly['findings'])->firstWhere('code', 'APPLICABLE_FROM_TOO_EARLY')['message']);
    }

    public function test_proposals_apply_only_within_their_applicable_dates(): void
    {
        $this->setupCompany('Synthetic Preview Dates');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $proposal = ['accept_punches_from' => '06:00', 'accept_punches_until' => '05:00', 'until_next_day' => true, 'applicable_from_date' => '2026-11-10', 'applicable_until_date' => '2026-11-20'];
        $source = fn (string $date, array $extra = []): string => $this->preview(['shift_id' => $general, 'attendance_date' => $date] + $extra)->assertOk()->json('attendance_punch_time_range.source');
        $from = fn (string $date, array $extra = []): string => $this->preview(['shift_id' => $general, 'attendance_date' => $date] + $extra)->assertOk()->json('attendance_punch_time_range.accept_punches_from');

        $this->assertSame(['whole_calendar_day', 'company_default', 'company_default', 'whole_calendar_day'], [
            $source('2026-11-09', ['proposed_company_default' => $proposal]),
            $source('2026-11-10', ['proposed_company_default' => $proposal]),
            $source('2026-11-20', ['proposed_company_default' => $proposal]),
            $source('2026-11-21', ['proposed_company_default' => $proposal]),
        ]);

        $this->addDefault()->assertCreated();
        $this->assertSame('2026-11-05T07:30:00+06:00', $from('2026-11-05', ['proposed_company_default' => $proposal]));
        $this->assertSame('2026-11-15T06:00:00+06:00', $from('2026-11-15', ['proposed_company_default' => $proposal]));
        $this->assertSame('whole_calendar_day', $source('2026-11-25', ['proposed_company_default' => $proposal]), 'After a dated proposal the closed predecessor no longer applies, as add() would close it.');
        $sameStart = $this->preview(['shift_id' => $general, 'proposed_company_default' => ['applicable_from_date' => '2026-10-01'] + $proposal])->assertOk()->json();
        $this->assertContains('DEFAULT_PERIOD_OVERLAP', array_column($sameStart['findings'], 'code'));

        $margins = ['proposed_shift_specific_punch_time' => ['minutes_before_start' => 30, 'minutes_after_end' => 30, 'applicable_from_date' => '2026-11-10']];
        $this->assertSame(['company_default', 'shift_specific_punch_time'], [$source('2026-11-09', $margins), $source('2026-11-10', $margins)]);
    }

    public function test_the_preview_writes_nothing_and_leaves_saved_settings_unchanged(): void
    {
        $company = $this->setupCompany('Synthetic Preview Read Only');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $this->addDefault()->assertCreated();
        $version = ShiftVersion::query()->where('shift_id', $general)->firstOrFail();
        $before = $this->footprint($company);
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|truncate|alter|create|drop)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->preview([
            'shift_id' => $general,
            'previous_shift_id' => $general,
            'next_shift_id' => $general,
            'proposed_company_default' => ['accept_punches_from' => '06:00', 'accept_punches_until' => '05:00', 'until_next_day' => true, 'applicable_from_date' => '2026-11-10'],
            'proposed_shift_specific_punch_time' => ['minutes_before_start' => 90, 'minutes_after_end' => 120, 'applicable_from_date' => '2026-11-10'],
        ])->assertOk();

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->footprint($company));
        $this->assertSame([null, null], [$version->fresh()->punch_before_start_minutes, $version->fresh()->punch_after_end_minutes]);
        $this->assertSame([1, '07:30:00'], [AttendancePunchWindowDefault::query()->where('company_id', $company->id)->count(), AttendancePunchWindowDefault::query()->where('company_id', $company->id)->value('opens_at')]);
    }

    public function test_the_preview_range_matches_the_attendance_calculation_window(): void
    {
        foreach ([
            ['General default', '08:00', '17:00', false, null, null, true],
            ['Night no default', '19:00', '03:00', true, null, null, false],
            ['Margins override', '06:00', '14:00', false, 45, 90, true],
        ] as [$name, $start, $end, $crosses, $before, $after, $withDefault]) {
            $company = $this->setupCompany('Synthetic Preview Parity '.$name);
            $shift = $this->shiftViaApi($name, $start, $end, $crosses, $before, $after);
            if ($withDefault) {
                $this->addDefault()->assertCreated();
            }
            $employee = $this->employee($company, 'PP-'.substr(md5($name), 0, 6));
            $this->assign($employee, $shift);

            $range = $this->preview(['shift_id' => $shift])->assertOk()->json('attendance_punch_time_range');
            $window = app(AttendanceDayProcessor::class)->window($company->id, $employee->id, '2026-11-16');

            $this->assertSame([$window['from']->toIso8601String(), $window['to']->toIso8601String()], [$range['accept_punches_from'], $range['accept_punches_until']], $name);
        }
    }

    public function test_access_validation_and_company_isolation(): void
    {
        $other = $this->setupCompany('Synthetic Preview Other');
        $foreignShift = $this->shiftViaApi('Foreign', '08:00', '17:00', false, null, null);
        $foreignVersion = ShiftVersion::query()->where('shift_id', $foreignShift)->value('id');
        $this->setupCompany('Synthetic Preview Access');
        $general = $this->shiftViaApi('General', '08:00', '17:00', false, null, null);
        $version = ShiftVersion::query()->where('shift_id', $general)->value('id');

        $this->preview(['shift_id' => $foreignShift])->assertNotFound();
        $this->preview(['shift_version_id' => $foreignVersion])->assertNotFound();
        $this->preview(['shift_id' => $general, 'next_shift_id' => $foreignShift])->assertUnprocessable()->assertJsonValidationErrors(['next_shift_id']);
        $this->preview(['shift_id' => $general, 'company_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->preview(['shift_id' => $general, 'employee_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->preview(['shift_id' => $general, 'shift_version_id' => $version])->assertUnprocessable()->assertJsonValidationErrors(['shift_id']);
        $this->preview([])->assertUnprocessable()->assertJsonValidationErrors(['shift_id', 'shift_version_id']);
        $this->preview(['shift_version_id' => $version, 'attendance_date' => '2025-06-01'])->assertUnprocessable()->assertJsonValidationErrors(['shift_version_id']);
        $this->preview(['shift_version_id' => $version])->assertOk()->assertJsonPath('shift.shift_version_id', $version);

        $this->signInFor($other, false);
        $this->preview(['shift_id' => $foreignShift])->assertForbidden();
    }

    public function test_legacy_mode_is_refused_and_one_sided_margins_and_finalized_periods_are_reported(): void
    {
        $this->setupCompany('Synthetic Preview Legacy', 'roster', 'margin_first_and_last');
        $legacyShift = $this->shiftViaApi('Legacy', '09:00', '17:30', false, null, null);
        $this->preview(['shift_id' => $legacyShift])->assertUnprocessable()->assertJsonValidationErrors(['company_id']);

        $company = $this->setupCompany('Synthetic Preview Warnings');
        $oneSided = $this->shiftViaApi('Before only', '08:00', '17:00', false, 30, null);
        $warning = $this->preview(['shift_id' => $oneSided, 'previous_shift_id' => $oneSided, 'next_shift_id' => $oneSided])->assertOk()->json();
        $this->assertSame('WARNING', $warning['verdict']);
        $this->assertContains('ONE_SIDED_SHIFT_PUNCH_TIME', array_column($warning['findings'], 'code'));

        AttendancePeriod::query()->create(['company_id' => $company->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'period_state' => 'finalized', 'finalized_by_user_id' => auth()->id(), 'finalized_at' => now()]);
        $finalized = $this->preview(['shift_id' => $oneSided, 'proposed_company_default' => ['accept_punches_from' => '07:30', 'accept_punches_until' => '04:00', 'until_next_day' => true, 'applicable_from_date' => '2026-11-10']])->assertOk()->json();
        $this->assertContains('IN_FINALIZED_PERIOD', array_column($finalized['findings'], 'code'));
        $this->assertSame('CONFLICT', $finalized['verdict']);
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
     * @param  array<string, mixed>  $input
     */
    private function preview(array $input): TestResponse
    {
        return $this->postJson('/api/attendance/setup/punch-window/preview', $input + ($input === [] ? [] : ['attendance_date' => '2026-11-16']));
    }

    private function addDefault(): TestResponse
    {
        return $this->postJson('/api/attendance/setup/punch-window-defaults', ['opens_at' => '07:30', 'closes_at' => '04:00', 'closes_next_day' => true, 'effective_from' => '2026-10-01']);
    }

    private function shiftViaApi(string $name, string $start, string $end, bool $crosses, ?int $before, ?int $after): string
    {
        $shiftId = collect($this->postJson('/api/attendance/setup/shifts', ['name' => $name])->assertCreated()->json('shifts'))->firstWhere('name', $name)['id'];
        $this->postJson('/api/attendance/setup/shifts/'.$shiftId.'/versions', ['start_time' => $start, 'end_time' => $end, 'crosses_midnight' => $crosses, 'effective_from' => '2026-01-01', 'punch_before_start_minutes' => $before, 'punch_after_end_minutes' => $after])->assertCreated();

        return $shiftId;
    }

    private function employee(Company $company, string $code): Employee
    {
        return $this->employedSince(Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]));
    }

    private function assign(Employee $employee, string $shiftId): void
    {
        $this->postJson('/api/roster/assignments', ['employee_ids' => [$employee->id], 'shift_id' => $shiftId, 'effective_from' => '2026-01-01'])->assertCreated();
    }

    private function punch(Company $company, Employee $employee, string $eventAt): void
    {
        app(PunchRecordingRegistry::class)->record($company->id, ['employee_id' => $employee->id, 'identity_value' => $employee->employee_code, 'source_name' => 'synthetic preview test', 'event_at' => $eventAt]);
    }

    /**
     * @return array<string, int>
     */
    private function footprint(Company $company): array
    {
        $counts = [];
        foreach (['punch_events', 'attendance_day_results', 'attendance_day_result_versions', 'audit_events', 'shift_versions', 'attendance_punch_window_defaults', 'attendance_policies'] as $table) {
            $counts[$table] = DB::table($table)->where('company_id', $company->id)->count();
        }

        return $counts;
    }
}
