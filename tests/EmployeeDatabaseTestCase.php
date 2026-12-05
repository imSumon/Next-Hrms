<?php

namespace Tests;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;

abstract class EmployeeDatabaseTestCase extends TestCase
{
    use DatabaseTransactions;

    public function createApplication()
    {
        $app = parent::createApplication();

        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql.url', null);
        $app['config']->set('database.connections.pgsql.host', '127.0.0.1');
        $app['config']->set('database.connections.pgsql.port', '5432');
        $app['config']->set('database.connections.pgsql.database', 'proedge_new_hrms_test');

        return $app;
    }

    /**
     * UX-NAV-01B: a member who may read the directory without managing employees,
     * through an operational grant (manage_roster) rather than a role name.
     */
    /**
     * ATT-FIX-01C (H9): the dedicated grant for independently deciding attendance corrections.
     */
    protected function grantCorrectionDecision(Company $company, User $user): void
    {
        \App\Models\AttendancePayrollActionGrant::query()->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'action_key' => \App\Models\AttendancePayrollActionGrant::DECIDE_ATTENDANCE_CORRECTION,
            'authorized_at' => now(),
        ]);
    }

    /**
     * ATT-FIX-01B2 (H8): a synthetic employment episode, so attendance fixtures describe a
     * real employee (attendance refuses an employee with no employment record). Open from
     * 2000-01-01, before every synthetic work date used by the attendance tests.
     */
    protected function employedSince(\App\Models\Employee $employee, string $joiningDate = '2000-01-01'): \App\Models\Employee
    {
        \App\Models\EmploymentEpisode::query()->create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'joining_date' => $joiningDate,
            'last_working_date' => null,
            'episode_status' => 'Open',
        ]);

        return $employee;
    }

    protected function signInAsDirectoryViewer(Company $company): User
    {
        $user = $this->signInFor($company, false);
        \App\Models\AttendancePayrollActionGrant::query()->create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'action_key' => \App\Models\AttendancePayrollActionGrant::MANAGE_ROSTER,
            'authorized_at' => now(),
        ]);

        return $user;
    }

    protected function signInFor(Company $company, bool $manage = true, string $status = 'active', bool $manageMasters = false): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic Clerk',
            'email' => 'clerk-'.strtolower((string) Str::ulid()).'@example.test',
            'password' => 'synthetic-passphrase-1',
        ]);

        CompanyMembership::query()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'status' => $status,
            'can_manage_employees' => $manage,
            'can_manage_organization_masters' => $manageMasters,
        ]);

        $this->actingAs($user);
        if ($status === 'active') {
            $this->withSession([CompanyContext::SESSION_KEY => $company->id]);
        }

        return $user;
    }
}
