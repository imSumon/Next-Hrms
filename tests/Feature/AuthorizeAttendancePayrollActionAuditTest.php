<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * Step 19B M4-B4G: hrms:authorize-attendance-payroll-action writes an audit event
 * for every grant or revocation that changes a permission, without claiming an
 * operator identity the console cannot authenticate.
 */
class AuthorizeAttendancePayrollActionAuditTest extends EmployeeDatabaseTestCase
{
    private const ACTION = AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('proedge_new_hrms_test', DB::selectOne('select current_database() as d')->d);
    }

    public function test_grant_and_revoke_are_audited_once_with_honest_console_provenance(): void
    {
        [$company, $user] = $this->member();
        $other = Company::query()->create(['company_name' => 'Synthetic Grant Other', 'status' => 'Active']);

        $this->grant($user, $company)->assertSuccessful();
        $this->assertSame(1, $this->grants($user, $company));
        $event = $this->events($user, $company)->sole();
        $this->assertSame(AuditEvent::ACTION_ATTENDANCE_PAYROLL_ACTION_GRANTED, $event->action_kind);
        $this->assertNull($event->acting_user_id, 'The console never claims an acting user.');
        $this->assertSame(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => self::ACTION, 'operation' => 'grant', 'granted' => true],
            array_intersect_key($event->new_value, array_flip(['user_id', 'company_id', 'action_key', 'operation', 'granted'])));
        $this->assertSame('unauthenticated_console', $event->new_value['console']['operator_identity']);
        $this->assertSame('hrms:authorize-attendance-payroll-action', $event->new_value['console']['command']);

        // Repeating the grant changes no permission: still one row, no new audit event.
        $this->grant($user, $company)->assertSuccessful();
        $this->assertSame(1, $this->grants($user, $company));
        $this->assertSame(1, $this->events($user, $company)->count());

        $this->grant($user, $company, ['--revoke' => true])->assertSuccessful();
        $this->assertSame(0, $this->grants($user, $company));
        $revoked = $this->events($user, $company)->where('action_kind', AuditEvent::ACTION_ATTENDANCE_PAYROLL_ACTION_REVOKED)->sole();
        $this->assertNull($revoked->acting_user_id);
        $this->assertSame('revoke', $revoked->new_value['operation']);

        // Revoking again removes nothing and records nothing; no other company is touched.
        $this->grant($user, $company, ['--revoke' => true])->assertSuccessful();
        $this->assertSame(2, $this->events($user, $company)->count());
        $this->assertSame(0, AuditEvent::query()->where('company_id', $other->id)->count());
    }

    public function test_refused_grants_write_nothing(): void
    {
        [$company, $user] = $this->member('inactive');
        $audits = AuditEvent::query()->count();
        $grants = AttendancePayrollActionGrant::query()->count();

        $this->grant($user, $company)->expectsOutputToContain('does not have an active membership')->assertFailed();
        $this->artisan('hrms:authorize-attendance-payroll-action', ['--database' => 'proedge_new_hrms_test', '--email' => $user->email, '--company' => $company->id, '--action' => 'not_a_real_action'])
            ->expectsOutputToContain('a known action are required')->assertFailed();
        $this->artisan('hrms:authorize-attendance-payroll-action', ['--database' => 'proedge_new_hrms_test', '--email' => 'nobody-'.Str::ulid().'@example.test', '--company' => $company->id, '--action' => self::ACTION])
            ->expectsOutputToContain('does not exist')->assertFailed();
        $this->app['env'] = 'production';
        try {
            $this->grant($user, $company)->expectsOutputToContain('local or testing')->assertFailed();
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame($audits, AuditEvent::query()->count());
        $this->assertSame($grants, AttendancePayrollActionGrant::query()->count());
    }

    /**
     * @return array{0: Company, 1: User}
     */
    private function member(string $status = 'active'): array
    {
        $company = Company::query()->create(['company_name' => 'Synthetic Grant Company', 'status' => 'Active']);
        $user = User::query()->create(['name' => 'Synthetic Grantee', 'email' => 'grantee-'.strtolower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => $status, 'can_manage_employees' => false, 'can_manage_organization_masters' => false]);

        return [$company, $user];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function grant(User $user, Company $company, array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('hrms:authorize-attendance-payroll-action', ['--database' => 'proedge_new_hrms_test', '--email' => $user->email, '--company' => $company->id, '--action' => self::ACTION] + $extra);
    }

    private function grants(User $user, Company $company): int
    {
        return AttendancePayrollActionGrant::query()->where('user_id', $user->id)->where('company_id', $company->id)->where('action_key', self::ACTION)->count();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, AuditEvent>
     */
    private function events(User $user, Company $company): \Illuminate\Database\Eloquent\Collection
    {
        return AuditEvent::query()->where('company_id', $company->id)->where('subject_kind', AuditEvent::SUBJECT_ATTENDANCE_PAYROLL_ACTION_GRANT)->where('subject_id', $user->id)->orderBy('acted_at')->orderBy('id')->get();
    }
}
