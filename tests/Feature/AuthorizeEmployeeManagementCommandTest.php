<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Tests\EmployeeDatabaseTestCase;

class AuthorizeEmployeeManagementCommandTest extends EmployeeDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'local';
    }

    public function test_grant_and_revoke_change_only_the_selected_membership_and_are_audited_once(): void
    {
        $company = $this->company('Synthetic Grant Own');
        $other = $this->company('Synthetic Grant Other');
        $user = $this->user();
        $target = $this->membership($user, $company);
        $sameUserOtherCompany = $this->membership($user, $other);
        $peer = $this->membership($this->user(), $company);

        $this->run_command($user->email, $company->id, 'grant')->assertSuccessful();
        $this->run_command(strtoupper($user->email), $company->id, 'grant')->expectsOutputToContain('already granted')->assertSuccessful();

        $this->assertTrue($target->fresh()->can_manage_employees);
        $this->assertFalse($sameUserOtherCompany->fresh()->can_manage_employees);
        $this->assertFalse($peer->fresh()->can_manage_employees);
        $events = AuditEvent::query()->where('subject_id', $target->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame(AuditEvent::ACTION_EMPLOYEE_MANAGEMENT_GRANTED, $events[0]->action_kind);
        $this->assertSame(AuditEvent::SUBJECT_COMPANY_MEMBERSHIP, $events[0]->subject_kind);
        $this->assertSame($company->id, $events[0]->company_id);
        $this->assertSame(['can_manage_employees' => false], $events[0]->previous_value);
        $this->assertSame(['can_manage_employees' => true, 'operation' => 'grant', 'user_id' => $user->id, 'company_id' => $company->id], $events[0]->new_value);

        $this->run_command($user->email, $company->id, 'revoke')->assertSuccessful();
        $this->run_command($user->email, $company->id, 'revoke')->expectsOutputToContain('already revoked')->assertSuccessful();
        $this->assertFalse($target->fresh()->can_manage_employees);
        $this->assertSame([AuditEvent::ACTION_EMPLOYEE_MANAGEMENT_GRANTED, AuditEvent::ACTION_EMPLOYEE_MANAGEMENT_REVOKED], AuditEvent::query()->where('subject_id', $target->id)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all());
        $this->assertSame(0, AuditEvent::query()->whereIn('subject_id', [$sameUserOtherCompany->id, $peer->id])->count());
    }

    public function test_missing_inactive_unknown_and_invalid_targets_are_refused_without_changes(): void
    {
        $company = $this->company('Synthetic Grant Refusal');
        $inactiveCompany = Company::query()->create(['company_name' => 'Synthetic Grant Withdrawn', 'status' => 'withdrawn']);
        $member = $this->user();
        $inactive = $this->membership($member, $company, 'inactive');
        $outsider = $this->user();

        $this->run_command($member->email, $company->id, 'grant')->expectsOutputToContain('active membership')->assertFailed();
        $this->run_command($outsider->email, $company->id, 'grant')->expectsOutputToContain('active membership')->assertFailed();
        $this->run_command('nobody-'.Str::lower((string) Str::ulid()).'@example.test', $company->id, 'grant')->expectsOutputToContain('does not exist')->assertFailed();
        $this->run_command($member->email, (string) Str::ulid(), 'grant')->expectsOutputToContain('company does not exist')->assertFailed();
        $this->run_command($member->email, $inactiveCompany->id, 'grant')->expectsOutputToContain('not active')->assertFailed();
        $this->run_command($member->email, $company->id, 'promote')->assertFailed();
        $this->artisan('hrms:authorize-employee-management', ['--database' => 'proedge_new_hrms_test', '--email' => $member->email, '--company' => $company->id])->assertFailed();

        $this->assertFalse($inactive->fresh()->can_manage_employees);
        $this->assertSame(0, AuditEvent::query()->where('company_id', $company->id)->count());
    }

    public function test_the_command_runs_only_in_the_local_environment(): void
    {
        $company = $this->company('Synthetic Grant Environment');
        $user = $this->user();
        $membership = $this->membership($user, $company);
        $this->app['env'] = 'production';

        $this->run_command($user->email, $company->id, 'grant')->expectsOutputToContain('only when APP_ENV is local')->assertFailed();
        $this->assertFalse($membership->fresh()->can_manage_employees);
    }

    private function run_command(string $email, string $companyId, string $operation): PendingCommand
    {
        return $this->artisan('hrms:authorize-employee-management', ['--database' => 'proedge_new_hrms_test', '--email' => $email, '--company' => $companyId, '--operation' => $operation]);
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    private function user(): User
    {
        return User::query()->create(['name' => 'Synthetic Grant User', 'email' => 'grant-'.Str::lower((string) Str::ulid()).'@example.test', 'password' => 'synthetic-passphrase-1']);
    }

    private function membership(User $user, Company $company, string $status = 'active'): CompanyMembership
    {
        return CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => $status, 'can_manage_employees' => false]);
    }
}
