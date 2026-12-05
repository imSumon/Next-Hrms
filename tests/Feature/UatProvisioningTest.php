<?php

namespace Tests\Feature;

use App\Models\AttendancePolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Uat\UatProvisioner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * Phase 1 UAT provisioning against the test database, inside the test
 * transaction. Credentials go to a temporary directory outside the repository.
 */
class UatProvisioningTest extends EmployeeDatabaseTestCase
{
    private const TABLES = ['companies', 'users', 'company_memberships', 'audit_events', 'punch_recording_writers', 'attendance_payroll_action_grants', 'leave_position_writers', 'leave_balance_confirmers', 'leave_approvers', 'leave_request_submitters', 'leave_cancellation_reviewers', 'leave_approval_settings', 'attendance_policies'];

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentials = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hrms-uat-credentials-'.Str::lower(Str::random(8));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->credentials.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->credentials);
        parent::tearDown();
    }

    public function test_the_preview_writes_nothing(): void
    {
        $before = $this->counts();
        // 46 on a database without the Phase 1 UAT records; 0 once they have been provisioned permanently (UAT-01A).
        $expected = $this->plannedCreates();
        if (! $this->permanentUatPresent()) {
            $this->assertSame(46, $expected);
        }

        $this->assertSame(0, Artisan::call('hrms:uat-provision'));

        $this->assertStringContainsString('Preview only. Nothing was written. '.$expected.' records would be created.', Artisan::output());
        $this->assertSame($before, $this->counts());
        $this->assertDirectoryDoesNotExist($this->credentials);
    }

    public function test_apply_creates_the_uat_records_once_with_audit_and_hidden_credentials(): void
    {
        $fingerprint = app(UatProvisioner::class)->fingerprint();
        $before = $this->counts();

        if ($this->plannedCreates() === 0) {
            // The Phase 1 UAT records already exist permanently: applying again must write nothing,
            // create no credentials and leave every non-UAT record as it was.
            $this->assertSame(0, $this->apply());
            $this->assertStringContainsString('Everything in the manifest already exists. Nothing was written.', Artisan::output());
            $this->assertSame($before, $this->counts());
            $this->assertSame($fingerprint, app(UatProvisioner::class)->fingerprint());
            $this->assertSame([], glob($this->credentials.DIRECTORY_SEPARATOR.'*.txt') ?: []);
            $companies = Company::query()->where('source_system', 'uat_phase1')->whereIn('company_code', ['UAT-ATL', 'UAT-ISO'])->orderBy('company_code')->pluck('company_name', 'company_code')->all();
            $this->assertSame(['UAT-ATL' => 'UAT Attendance Leave Co.', 'UAT-ISO' => 'UAT Isolation Co.'], $companies);
            $hr = CompanyMembership::query()->where('user_id', User::query()->where('email', 'uat.hr@example.test')->value('id'))->sole();
            $this->assertSame([true, true, 'UAT-ATL'], [$hr->can_manage_employees, $hr->can_manage_organization_masters, Company::query()->find($hr->company_id)->company_code]);
            $this->assertSame(1, DB::table('leave_approval_settings')->where('company_id', $hr->company_id)->where('approval_levels', 1)->count());

            return;
        }

        $this->assertSame(0, $this->apply());
        $output = Artisan::output();

        $delta = array_map(fn (int $after, int $was): int => $after - $was, $this->counts(), $before);
        $this->assertSame(array_combine(self::TABLES, [2, 12, 12, 46, 3, 9, 1, 1, 1, 1, 1, 1, 0]), array_combine(self::TABLES, $delta));
        $this->assertSame($fingerprint, app(UatProvisioner::class)->fingerprint());
        $companies = Company::query()->where('source_system', 'uat_phase1')->orderBy('company_code')->pluck('company_name', 'company_code')->all();
        $this->assertSame(['UAT-ATL' => 'UAT Attendance Leave Co.', 'UAT-ISO' => 'UAT Isolation Co.'], $companies);
        $hr = CompanyMembership::query()->where('user_id', User::query()->where('email', 'uat.hr@example.test')->value('id'))->sole();
        $this->assertSame([true, true, 'UAT-ATL'], [$hr->can_manage_employees, $hr->can_manage_organization_masters, Company::query()->find($hr->company_id)->company_code]);
        $this->assertSame(1, DB::table('leave_approval_settings')->where('company_id', $hr->company_id)->where('approval_levels', 1)->count());

        $files = glob($this->credentials.DIRECTORY_SEPARATOR.'*.txt');
        $this->assertCount(1, $files);
        $this->assertStringContainsString($files[0], $output);
        $lines = array_values(array_filter(file($files[0], FILE_IGNORE_NEW_LINES), fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')));
        $this->assertCount(12, $lines);
        foreach ($lines as $line) {
            [$email, $password] = explode("\t", $line);
            $this->assertTrue(Hash::check($password, (string) User::query()->where('email', $email)->value('password')));
            $this->assertStringNotContainsString($password, $output);
        }

        $audit = AuditEvent::query()->where('action_kind', UatProvisioner::ACTION_USER)->where('subject_id', User::query()->where('email', 'uat.outsider@example.test')->value('id'))->sole();
        $this->assertSame(['UAT provisioning by Synthetic Operator: Synthetic UAT test', 'Synthetic Operator', 'UAT-ISO', 'uat.outsider@example.test'], [$audit->reason, $audit->new_value['operator'], $audit->new_value['company_code'], $audit->new_value['email']]);
        $this->assertSame(17, AuditEvent::query()->where('action_kind', UatProvisioner::ACTION_GRANT)->count());

        $afterFirst = $this->counts();
        $this->assertSame(0, $this->apply());
        $this->assertStringContainsString('Everything in the manifest already exists. Nothing was written.', Artisan::output());
        $this->assertSame($afterFirst, $this->counts());
        $this->assertCount(1, glob($this->credentials.DIRECTORY_SEPARATOR.'*.txt'));
    }

    public function test_non_uat_targets_real_users_and_unsafe_options_are_refused(): void
    {
        $before = $this->counts();

        $this->assertRefusedWith($this->apply(['--manifest' => $this->manifest(['companies' => ['PRO-EDGE' => ['name' => 'Client']]])]), 'The manifest may only name the companies UAT-ATL and UAT-ISO.');
        $this->assertRefusedWith($this->apply(['--manifest' => $this->manifest(['users' => [['key' => 'X', 'name' => 'X', 'email' => 'x@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => [], 'password' => 'not-allowed']]])]), 'The manifest must not contain credentials.');
        $this->assertRefusedWith($this->apply(['--manifest' => $this->manifest(['users' => [['key' => 'X', 'name' => 'X', 'email' => 'owner@gmail.com', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []]]])]), 'Every UAT user needs a unique uat.*@example.test email; owner@gmail.com is not allowed.');
        // A manifest with one not-yet-existing user always needs a credentials file, whether or not the
        // permanent Phase 1 records exist, so the repository-path refusal is always exercised.
        $this->assertRefusedWith($this->apply(['--credentials-dir' => base_path('storage/uat-credentials-test'), '--manifest' => $this->manifest(['users' => array_merge($this->manifestUsers(), [['key' => 'X9', 'name' => 'Synthetic Extra', 'email' => 'uat.synthetic-extra@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []]])])]), 'Credentials must be stored outside the repository.');
        $this->assertDirectoryDoesNotExist(base_path('storage/uat-credentials-test'));
        $this->assertRefusedWith(Artisan::call('hrms:uat-provision', ['--apply' => true, '--credentials-dir' => $this->credentials]), 'Applying UAT provisioning needs --operator and --reason.');
        $this->assertSame($before, $this->counts());

        // A real (non-UAT) user holding a manifest email is refused. The email is one that never exists
        // permanently, so the check is the same with or without the provisioned Phase 1 accounts.
        $client = Company::query()->create(['company_name' => 'Synthetic Client', 'status' => 'Active']);
        $real = User::query()->create(['name' => 'Synthetic Real User', 'email' => 'uat.synthetic-real@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $real->id, 'company_id' => $client->id, 'status' => 'active', 'can_manage_employees' => false]);
        $withRealUser = $this->counts();
        $this->assertRefusedWith($this->apply(['--manifest' => $this->manifest(['users' => array_merge($this->manifestUsers(), [['key' => 'X8', 'name' => 'Synthetic Real User', 'email' => 'uat.synthetic-real@example.test', 'company' => 'UAT-ATL', 'flags' => [], 'grants' => []]])])]), 'The email uat.synthetic-real@example.test belongs to an existing user outside the UAT companies. Nothing was changed.');
        $this->assertSame($withRealUser, $this->counts());

        if (! Company::query()->where('company_code', 'UAT-ATL')->exists()) {
            $client->forceFill(['company_code' => 'UAT-ATL'])->save();
            $this->assertRefusedWith(Artisan::call('hrms:uat-provision'), 'Company code UAT-ATL belongs to a company that is not a UAT company. Nothing was changed.');
        } else {
            // The code is held by the permanent UAT company; a client cannot take it (unique), and the holder is a UAT company.
            $this->assertSame('uat_phase1', Company::query()->where('company_code', 'UAT-ATL')->value('source_system'));
        }
        $this->assertSame([], glob($this->credentials.DIRECTORY_SEPARATOR.'*.txt'));
    }

    public function test_production_and_unauthorized_databases_are_refused(): void
    {
        $before = $this->counts();
        $this->app['env'] = 'production';
        $production = $this->apply();
        $productionOutput = Artisan::output();
        $this->app['env'] = 'testing';
        $this->assertSame(1, $production);
        $this->assertStringContainsString('UAT provisioning runs only when APP_ENV is local or testing.', $productionOutput);

        $this->app->instance(UatProvisioner::class, new UatProvisioner(['proedge_new_hrms']));
        $this->assertRefusedWith($this->apply(), 'The connected database proedge_new_hrms_test is not an allowed UAT database.');
        $this->assertRefusedWith(Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'UAT-ATL']), 'The connected database proedge_new_hrms_test is not an allowed UAT database.');
        $this->assertSame($before, $this->counts());
    }

    public function test_policy_fields_are_set_only_on_a_uat_policy_with_audit(): void
    {
        $this->apply();
        $company = Company::query()->where('company_code', 'UAT-ATL')->sole();
        $this->assertRefusedWith(Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'PRO-EDGE']), 'Attendance policy fields can only be set on UAT-ATL or UAT-ISO from the manifest.');
        $policy = AttendancePolicy::query()->where('company_id', $company->id)->first();
        if ($policy === null) {
            $this->assertRefusedWith(Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'UAT-ATL']), 'UAT company UAT-ATL has no attendance policy yet. Create it in Attendance Setup first.');
            $policy = AttendancePolicy::query()->create(['company_id' => $company->id, 'timezone' => 'Asia/Dhaka', 'shift_winner' => 'default', 'punch_selection' => 'first_and_last', 'present_status_code' => 'P', 'incomplete_status_code' => 'A', 'correction_fields' => '']);
        } else {
            // The persistent UAT-ATL fixture already has a policy: restore the pre-provisioning
            // fields inside this test's rollback transaction so the same flow is exercised.
            $policy->forceFill(['non_working_status_code' => null, 'non_working_attended_status_code' => null, 'correction_fields' => '', 'missing_punch_requests' => false])->save();
        }
        $fingerprint = app(UatProvisioner::class)->fingerprint();
        $auditsBefore = AuditEvent::query()->where('action_kind', UatProvisioner::ACTION_POLICY_FIELDS)->pluck('id');

        $this->assertSame(0, Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'UAT-ATL']));
        $this->assertStringContainsString('Preview only. Nothing was written.', Artisan::output());
        $this->assertNull($policy->fresh()->non_working_status_code);

        $this->assertSame(0, Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'UAT-ATL', '--apply' => true, '--operator' => 'Synthetic Operator', '--reason' => 'Synthetic policy fields']));
        $fresh = $policy->fresh();
        $this->assertSame(['O', 'OW', 'status_code', true], [$fresh->non_working_status_code, $fresh->non_working_attended_status_code, $fresh->correction_fields, (bool) $fresh->missing_punch_requests]);
        $audit = AuditEvent::query()->where('action_kind', UatProvisioner::ACTION_POLICY_FIELDS)->whereNotIn('id', $auditsBefore)->sole();
        $this->assertSame([$company->id, (string) $policy->id, 'UAT provisioning by Synthetic Operator: Synthetic policy fields', null], [$audit->company_id, $audit->subject_id, $audit->reason, $audit->previous_value['non_working_status_code']]);
        $this->assertSame($fingerprint, app(UatProvisioner::class)->fingerprint());

        $this->assertSame(0, Artisan::call('hrms:uat-attendance-policy-fields', ['--company' => 'UAT-ATL', '--apply' => true, '--operator' => 'Synthetic Operator', '--reason' => 'Repeat']));
        $this->assertStringContainsString('already matches the manifest. Nothing was written.', Artisan::output());
        $this->assertSame(1, AuditEvent::query()->where('action_kind', UatProvisioner::ACTION_POLICY_FIELDS)->whereNotIn('id', $auditsBefore)->count());
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function apply(array $options = []): int
    {
        return Artisan::call('hrms:uat-provision', $options + ['--apply' => true, '--operator' => 'Synthetic Operator', '--reason' => 'Synthetic UAT test', '--credentials-dir' => $this->credentials]);
    }

    /**
     * Records the approved manifest would create on this database (read-only plan).
     */
    private function plannedCreates(): int
    {
        $provisioner = app(UatProvisioner::class);
        $steps = $provisioner->plan($provisioner->loadManifest(base_path('database/uat/phase1.php')));

        return count(array_filter($steps, fn (array $step): bool => $step['state'] === 'create'));
    }

    private function permanentUatPresent(): bool
    {
        return Company::query()->where('source_system', 'uat_phase1')->whereIn('company_code', ['UAT-ATL', 'UAT-ISO'])->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function manifestUsers(): array
    {
        return (require base_path('database/uat/phase1.php'))['users'];
    }

    private function assertRefusedWith(int $exitCode, string $message): void
    {
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($message, Artisan::output());
    }

    /**
     * @return list<int>
     */
    private function counts(): array
    {
        return array_map(fn (string $table): int => DB::table($table)->count(), self::TABLES);
    }

    /**
     * A temporary manifest replacing parts of the approved one.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function manifest(array $overrides): string
    {
        $manifest = array_replace(require base_path('database/uat/phase1.php'), $overrides);
        if (! is_dir($this->credentials)) {
            mkdir($this->credentials, 0700, true);
        }
        $path = $this->credentials.DIRECTORY_SEPARATOR.'manifest-'.Str::lower(Str::random(6)).'.php';
        file_put_contents($path, '<?php return '.var_export($manifest, true).';');

        return $path;
    }
}
