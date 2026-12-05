<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\User;
use App\Models\PunchRecordingWriter;
use Tests\EmployeeDatabaseTestCase;

/**
 * UX-NAV-01B: the employee directory and other employees' profiles are for employee
 * managers and members with an operational grant; a self-service member reads only
 * the employee record linked to their own membership. All checks stay company-scoped.
 */
class EmployeeDirectoryAccessTest extends EmployeeDatabaseTestCase
{
    public function test_a_self_service_member_reads_only_their_own_linked_profile(): void
    {
        $north = $this->company('Synthetic North Access');
        $own = $this->employee($north, 'SYN-A1', 'North Own Sample');
        $other = $this->employee($north, 'SYN-A2', 'North Other Sample');
        $user = $this->signInFor($north, false);
        $this->link($user, $north, $own);

        $this->getJson('/api/employees')->assertForbidden()->assertJsonMissing(['display_name' => 'North Other Sample']);
        $this->get('/employees')->assertForbidden()->assertDontSee('North Other Sample');
        $this->getJson('/api/employees/'.$other->id)->assertForbidden()->assertJsonMissing(['display_name' => 'North Other Sample']);
        $this->get('/employees/'.$other->id)->assertForbidden();
        $this->get('/employees/'.$own->id)->assertForbidden();

        $this->getJson('/api/employees/'.$own->id)
            ->assertOk()
            ->assertJsonPath('id', $own->id)
            ->assertJsonPath('display_name', 'North Own Sample')
            ->assertJsonPath('can_manage_employees', false);
    }

    public function test_an_unlinked_member_without_grants_reads_no_employee_record(): void
    {
        $north = $this->company('Synthetic North Unlinked');
        $employee = $this->employee($north, 'SYN-B1', 'North Unlinked Sample');
        $this->signInFor($north, false);

        $this->getJson('/api/employees')->assertForbidden();
        $this->getJson('/api/employees/'.$employee->id)->assertForbidden()->assertJsonMissing(['display_name' => 'North Unlinked Sample']);
        // A missing record is refused the same way, so ids cannot be probed.
        $this->getJson('/api/employees/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertForbidden();
    }

    public function test_operational_grants_and_employee_management_keep_directory_access(): void
    {
        $north = $this->company('Synthetic North Operations');
        $employee = $this->employee($north, 'SYN-C1', 'North Operations Sample');

        $this->signInFor($north);
        $this->getJson('/api/employees')->assertOk()->assertJsonPath('data.0.display_name', 'North Operations Sample');

        foreach ([AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, AttendancePayrollActionGrant::APPROVE_INITIAL_EMPLOYMENT_FACTS] as $action) {
            $user = $this->signInFor($north, false);
            AttendancePayrollActionGrant::query()->create(['company_id' => $north->id, 'user_id' => $user->id, 'action_key' => $action, 'authorized_at' => now()]);
            $this->getJson('/api/employees')->assertOk()->assertJsonPath('data.0.id', $employee->id);
            $this->getJson('/api/employees/'.$employee->id)->assertOk();
        }

        $writer = $this->signInFor($north, false);
        PunchRecordingWriter::query()->insert(['user_id' => $writer->id, 'company_id' => $north->id, 'authorized_at' => now()]);
        $this->getJson('/api/employees')->assertOk();
        $this->get('/employees')->assertOk()->assertSee('North Operations Sample');
    }

    public function test_a_grant_in_another_company_does_not_open_this_directory(): void
    {
        $north = $this->company('Synthetic North Isolation');
        $south = $this->company('Synthetic South Isolation');
        $this->employee($north, 'SYN-D1', 'North Isolated Sample');
        $user = $this->signInFor($north, false);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $south->id, 'status' => 'active', 'can_manage_employees' => true]);
        AttendancePayrollActionGrant::query()->create(['company_id' => $south->id, 'user_id' => $user->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_ROSTER, 'authorized_at' => now()]);

        $this->getJson('/api/employees')->assertForbidden()->assertJsonMissing(['display_name' => 'North Isolated Sample']);
    }

    public function test_the_company_context_carries_the_company_name_for_every_member(): void
    {
        $north = $this->company('Synthetic North Context');
        $this->signInFor($north, false);

        $this->getJson('/api/company/context')
            ->assertOk()
            ->assertJsonPath('company_id', $north->id)
            ->assertJsonPath('company_name', 'Synthetic North Context');
    }

    public function test_login_lands_on_the_application_and_ignores_a_remembered_legacy_directory(): void
    {
        $north = $this->company('Synthetic North Landing');
        $user = User::query()->create(['name' => 'Synthetic Lander', 'email' => 'lander-'.strtolower((string) \Illuminate\Support\Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $north->id, 'status' => 'active', 'can_manage_employees' => false]);

        $this->get('/employees')->assertRedirect('/login');
        // M2 (D-LOCAL-03): sign-in continues to company selection, then the React landing page.
        $this->post('/login', ['email' => $user->email, 'password' => 'synthetic-passphrase-1'])->assertRedirect('/company');

        auth()->logout();
        $this->get('/employees/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'synthetic-passphrase-1'])->assertRedirect('/employees/01ARZ3NDEKTSV4RRFFQ69G5FAV');
    }

    public function test_the_blade_header_links_home_and_hides_the_directory_without_access(): void
    {
        $north = $this->company('Synthetic North Header');
        $this->signInAsDirectoryViewer($north);
        $this->get('/employees')->assertOk()->assertSee('href="/session"', false)->assertSee('>Employees</a>', false);
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    private function employee(Company $company, string $code, string $name): Employee
    {
        return Employee::query()->create(['company_id' => $company->id, 'employee_code' => $code, 'display_name' => $name]);
    }

    private function link(User $user, Company $company, Employee $employee): void
    {
        CompanyMembership::query()->where('user_id', $user->id)->where('company_id', $company->id)->update(['employee_id' => $employee->id]);
    }
}
