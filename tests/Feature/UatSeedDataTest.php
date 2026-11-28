<?php

namespace Tests\Feature;

use App\Attendance\AttendanceDayProcessor;
use App\Models\AttendancePeriod;
use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Department;
use App\Models\Employee;
use App\Models\PunchEvent;
use App\Models\ShiftAssignmentCandidate;
use App\Uat\UatFixtureSeeder;
use App\Uat\UatProvisioner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\EmployeeDatabaseTestCase;

/**
 * UAT-01C: the garments fixture for UAT-ATL. Every apply here runs inside the
 * test transaction and is rolled back; no UAT-ATL data is kept. The tests accept
 * both an empty UAT-ATL and one where the fixture was applied for UAT.
 */
class UatSeedDataTest extends EmployeeDatabaseTestCase
{
    private const MANIFEST = 'database/uat/atl_garments_v1.php';

    private const APPROVER = '01M7G7JRFMZEVSRZG7G4AR136Z';

    private const SYNTHETIC_OPERATOR = '01M59MGXSJZ2MJ5PY0SESDM417';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_the_default_preview_writes_nothing_and_counts_every_record(): void
    {
        $before = $this->atlCounts();
        $fingerprint = app(UatFixtureSeeder::class)->fingerprint($this->atl()->id);

        $this->assertSame(0, $this->fixture([]));
        $output = Artisan::output();

        $this->assertStringContainsString('Preview only. Nothing was written.', $output);
        $plan = app(UatFixtureSeeder::class)->plan(app(UatFixtureSeeder::class)->loadManifest(base_path(self::MANIFEST)), $this->atl());
        $this->assertSame(629, array_sum(array_column($plan['sections'], 'create')) + array_sum(array_column($plan['sections'], 'exists')));
        $this->assertSame([], $plan['conflicts']);
        $this->assertSame($before, $this->atlCounts());
        $this->assertSame($fingerprint, app(UatFixtureSeeder::class)->fingerprint($this->atl()->id));
    }

    public function test_only_the_local_test_database_and_uat_atl_are_accepted(): void
    {
        $before = $this->atlCounts();

        $this->refused($this->fixture(['--database' => 'proedge_new_hrms']), 'Confirm the target with --database=proedge_new_hrms_test');
        $this->refused(Artisan::call('hrms:uat-seed-data', ['--company' => 'UAT-ATL']), 'Confirm the target with --database=proedge_new_hrms_test');
        $this->refused($this->fixture(['--company' => 'UAT-ISO']), 'UAT fixtures may only target --company=UAT-ATL.');
        $this->refused(Artisan::call('hrms:uat-seed-data', ['--database' => 'proedge_new_hrms_test']), 'UAT fixtures may only target --company=UAT-ATL.');
        $this->app['env'] = 'production';
        try {
            $this->refused($this->fixture([]), 'UAT fixtures run only when APP_ENV is local or testing.');
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->refused($this->fixture(['--apply' => true]), 'Applying a UAT fixture needs --operator and --reason.');
        $this->assertSame($before, $this->atlCounts());
    }

    public function test_invalid_manifests_are_refused(): void
    {
        $this->refused($this->fixture(['--manifest' => $this->manifest(fn (array $m): array => $m + ['password' => 'not-allowed'])]), 'The manifest must not contain credentials.');
        $this->refused($this->fixture(['--manifest' => $this->manifest(function (array $m): array {
            $m['punches'][1]['source_event_id'] = $m['punches'][0]['source_event_id'];

            return $m;
        })]), 'Duplicate punch source event ids in the manifest.');
        $this->refused($this->fixture(['--manifest' => $this->manifest(function (array $m): array {
            $m['employees'][0]['department'] = 'NOPE';

            return $m;
        })]), 'Employee ATL-1001 names an unknown department or shift.');
        $this->refused($this->fixture(['--manifest' => $this->manifest(function (array $m): array {
            $m['expected_counts']['punches']++;

            return $m;
        })]), 'The manifest record counts do not match its expected_counts.');
        $this->refused($this->fixture(['--manifest' => $this->manifest(fn (array $m): array => ['company_code' => 'UAT-ISO'] + $m)]), 'The manifest must be the uat_atl_garments_v1 manifest for UAT-ATL in Asia/Dhaka.');
    }

    /**
     * State-aware (ATT-CALC-LOGIC-12): on an empty UAT-ATL the first apply creates all
     * 629 records; once the fixture has been applied for UAT (UAT-01C-2B) the same apply
     * must be a no-op. Either way the resulting UAT-ATL state and the protections hold.
     */
    public function test_apply_creates_the_exact_fixture_once_inside_uat_atl_only(): void
    {
        $atl = $this->atl();
        $outside = app(UatFixtureSeeder::class)->fingerprint($atl->id);
        $provisioner = app(UatProvisioner::class)->fingerprint();
        $grants = DB::table('attendance_payroll_action_grants')->count();
        $alreadyApplied = $this->alreadyApplied();
        $appliedEvents = AuditEvent::query()->where('company_id', $atl->id)->where('action_kind', UatFixtureSeeder::ACTION_APPLIED)->count();
        $countsBefore = $this->atlCounts();

        $this->assertSame(0, $this->apply());
        if ($alreadyApplied) {
            $this->assertStringContainsString('Everything in the fixture already exists. Nothing was written.', Artisan::output());
            $this->assertSame($countsBefore, $this->atlCounts());
            $this->assertSame($appliedEvents, AuditEvent::query()->where('company_id', $atl->id)->where('action_kind', UatFixtureSeeder::ACTION_APPLIED)->count());
        } else {
            $this->assertStringContainsString('629 UAT fixture records were created; 0 already existed.', Artisan::output());
        }

        $this->assertSame(20, Employee::query()->where('company_id', $atl->id)->count());
        $this->assertSame(20, DB::table('employment_episodes')->where('company_id', $atl->id)->where('episode_status', 'Open')->count());
        $this->assertSame(7, Department::query()->where('company_id', $atl->id)->count());
        $this->assertSame(477, PunchEvent::query()->where('company_id', $atl->id)->where('source_name', 'UAT synthetic device GZP-01')->count());
        $this->assertSame(20, DB::table('punch_identities')->where('company_id', $atl->id)->count());
        $this->assertSame(25, ShiftAssignmentCandidate::query()->where('company_id', $atl->id)->where('candidate_kind', 'roster')->where('roster_state', 'published')->count());
        $this->assertSame(30, ShiftAssignmentCandidate::query()->where('company_id', $atl->id)->where('candidate_kind', 'roster')->where('roster_state', 'draft')->count());
        $this->assertSame(20, ShiftAssignmentCandidate::query()->where('company_id', $atl->id)->where('candidate_kind', 'default')->count());
        $this->assertSame(7, DB::table('shifts')->where('company_id', $atl->id)->count());
        $this->assertSame(3, DB::table('leave_types')->where('company_id', $atl->id)->count());
        $this->assertSame('hybrid', AttendancePolicy::query()->where('company_id', $atl->id)->value('shift_winner'));
        $linked = CompanyMembership::query()->where('company_id', $atl->id)->whereNotNull('employee_id')->with('user')->get()->mapWithKeys(fn (CompanyMembership $m): array => [$m->user->email => Employee::query()->find($m->employee_id)->employee_code])->sortKeys()->all();
        $this->assertSame(['uat.e01@example.test' => 'ATL-1005', 'uat.e02@example.test' => 'ATL-1006', 'uat.e03@example.test' => 'ATL-1007', 'uat.e04@example.test' => 'ATL-1008', 'uat.e05@example.test' => 'ATL-1011'], $linked);
        $audit = AuditEvent::query()->where('company_id', $atl->id)->where('action_kind', UatFixtureSeeder::ACTION_APPLIED)->sole();
        if (! $alreadyApplied) {
            $this->assertSame('UAT fixture by Synthetic Operator: Synthetic fixture test', $audit->reason);
        }

        // Nothing is calculated, closed, handed off or granted by the fixture.
        $this->assertSame(0, DB::table('attendance_day_results')->where('company_id', $atl->id)->count());
        $this->assertSame(['open'], AttendancePeriod::query()->where('company_id', $atl->id)->pluck('period_state')->all());
        $this->assertSame(0, DB::table('attendance_payroll_handoffs')->where('company_id', $atl->id)->count());
        $this->assertSame($grants, DB::table('attendance_payroll_action_grants')->count());

        // Nothing outside UAT-ATL changed; protected accounts keep their grants.
        $this->assertSame($outside, app(UatFixtureSeeder::class)->fingerprint($atl->id));
        $this->assertSame($provisioner, app(UatProvisioner::class)->fingerprint());
        $this->assertSame(['approve_initial_employment_facts'], DB::table('attendance_payroll_action_grants')->where('user_id', self::APPROVER)->pluck('action_key')->all());
        $this->assertTrue(DB::table('attendance_payroll_action_grants')->where('user_id', self::SYNTHETIC_OPERATOR)->where('action_key', 'manage_attendance_setup')->exists());

        // A second apply is a no-op.
        $after = $this->atlCounts();
        $this->assertSame(0, $this->apply());
        $this->assertStringContainsString('Everything in the fixture already exists. Nothing was written.', Artisan::output());
        $this->assertSame($after, $this->atlCounts());
    }

    /**
     * State-aware (ATT-CALC-LOGIC-12): on an empty UAT-ATL a differing CUT department is
     * inserted (inside the test transaction); once the fixture has been applied the
     * stored CUT department is left untouched and a temporary manifest names it
     * differently instead. Either way one conflict refuses the whole apply.
     */
    public function test_a_conflicting_existing_record_refuses_the_whole_apply(): void
    {
        $atl = $this->atl();
        $options = [];
        if ($this->alreadyApplied()) {
            $options['--manifest'] = $this->manifest(function (array $m): array {
                $m['departments'][0]['name'] = 'Synthetic Other Cutting';

                return $m;
            });
        } else {
            Department::query()->create(['company_id' => $atl->id, 'code' => 'CUT', 'name' => 'Synthetic Other Cutting', 'status' => 'Active']);
        }
        $before = $this->atlCounts();
        $employees = Employee::query()->where('company_id', $atl->id)->count();

        $this->assertSame(1, $this->fixture($options));
        $this->assertStringContainsString('departments: CUT already exists with different values.', Artisan::output());
        $this->refused($this->fixture($options + ['--apply' => true, '--operator' => 'Synthetic Operator', '--reason' => 'Synthetic fixture test']), 'fixture record(s) conflict with existing data. Nothing was written.');

        $this->assertSame($before, $this->atlCounts());
        $this->assertSame($employees, Employee::query()->where('company_id', $atl->id)->count());
    }

    public function test_the_fixture_scenarios_follow_the_attendance_rules(): void
    {
        $this->assertSame(0, $this->apply());
        $atl = $this->atl();
        $employee = fn (string $code): string => Employee::query()->where('company_id', $atl->id)->where('employee_code', $code)->value('id');
        $processor = app(AttendanceDayProcessor::class);

        // S5: the early shift's Shift-Specific Punch Time wins over the company range.
        $window = $processor->window($atl->id, $employee('ATL-1002'), '2026-10-05');
        $this->assertSame(['2026-10-05T05:00:00+06:00', '2026-10-05T16:00:00+06:00'], [$window['from']->toIso8601String(), $window['to']->toIso8601String()]);
        $early = $processor->preview($atl->id, $employee('ATL-1002'), '2026-10-05');
        $this->assertSame('2026-10-05 05:49', $this->eventAt($early['selected_in_event_id']));

        // S6: the overnight punch-out belongs to the date the night shift starts.
        $night = $processor->preview($atl->id, $employee('ATL-1008'), '2026-10-01');
        $this->assertSame(['2026-10-01 18:54', '2026-10-02 02:58'], [$this->eventAt($night['selected_in_event_id']), $this->eventAt($night['selected_out_event_id'])]);

        // S8: the security handover punch is ambiguous, so both dates are refused (negative scenario).
        foreach (['2026-10-05', '2026-10-06'] as $date) {
            try {
                $processor->preview($atl->id, $employee('ATL-1020'), $date);
                $this->fail('The handover punch must be refused as ambiguous on '.$date.'.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('punch_window', $exception->errors());
                $this->assertStringContainsString('2026-10-06 07:08:00', $exception->errors()['punch_window'][0]);
            }
        }
        // The previews above wrote nothing.
        $this->assertSame(0, DB::table('attendance_day_results')->where('company_id', $atl->id)->count());
    }

    private function atl(): Company
    {
        return Company::query()->where('company_code', 'UAT-ATL')->sole();
    }

    /**
     * Whether the fixture is already fully applied to UAT-ATL. A partial state is
     * neither expected nor tested.
     */
    private function alreadyApplied(): bool
    {
        $seeder = app(UatFixtureSeeder::class);
        $creates = array_sum(array_column($seeder->plan($seeder->loadManifest(base_path(self::MANIFEST)), $this->atl())['sections'], 'create'));
        $this->assertContains($creates, [0, 629], 'UAT-ATL must be either empty or fully provisioned with the fixture.');

        return $creates === 0;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function fixture(array $options): int
    {
        return Artisan::call('hrms:uat-seed-data', $options + ['--database' => 'proedge_new_hrms_test', '--company' => 'UAT-ATL']);
    }

    private function apply(): int
    {
        return $this->fixture(['--apply' => true, '--operator' => 'Synthetic Operator', '--reason' => 'Synthetic fixture test']);
    }

    private function refused(int $exitCode, string $message): void
    {
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($message, Artisan::output());
    }

    private function manifest(callable $change): string
    {
        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hrms-uat-fixture-'.Str::lower(Str::random(8)).'.php';
        file_put_contents($file, '<?php return '.var_export($change(require base_path(self::MANIFEST)), true).';');
        $this->temporaryFiles[] = $file;

        return $file;
    }

    /**
     * @return array<string, int>
     */
    private function atlCounts(): array
    {
        $atl = $this->atl()->id;
        $counts = [];
        foreach (['employees', 'departments', 'designations', 'branches', 'shifts', 'punch_identities', 'punch_events', 'shift_assignment_candidates', 'attendance_policies', 'attendance_periods', 'leave_types', 'audit_events', 'attendance_calendar_days'] as $table) {
            $counts[$table] = DB::table($table)->where('company_id', $atl)->count();
        }

        return $counts;
    }

    private function eventAt(?string $eventId): string
    {
        return Carbon::parse((string) DB::table('punch_events')->where('id', $eventId)->value('event_at'))->timezone('Asia/Dhaka')->format('Y-m-d H:i');
    }
}
