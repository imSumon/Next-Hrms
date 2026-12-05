<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\EmployeeDatabaseTestCase;

/**
 * M2 (D-LOCAL-03): every company-scoped user selects an authorized company after
 * signing in, even with a single membership; only active memberships in active
 * companies can be listed, selected or kept. Runs on proedge_new_hrms_test.
 */
class CompanySelectionTest extends EmployeeDatabaseTestCase
{
    private function company(string $name, string $status = 'Active'): Company
    {
        return Company::query()->create(['company_name' => $name.' '.Str::lower((string) Str::ulid()), 'status' => $status]);
    }

    private function member(Company ...$companies): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic Selector',
            'email' => 'selector-'.strtolower((string) Str::ulid()).'@example.test',
            'password' => 'synthetic-passphrase-1',
        ]);
        foreach ($companies as $company) {
            CompanyMembership::query()->create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'status' => 'active',
                'can_manage_employees' => true,
                'can_manage_organization_masters' => false,
            ]);
        }

        return $user;
    }

    public function test_a_single_membership_is_not_selected_automatically(): void
    {
        $company = $this->company('Synthetic Single');
        $this->actingAs($this->member($company));

        $this->getJson('/api/company/context')->assertStatus(403)->assertJson(['message' => 'An active company must be selected.']);
        $this->get('/employees')->assertRedirect(route('company.choose'));

        $this->get('/company')->assertOk()->assertSee($company->company_name)->assertSee('1 authorized company')
            // Compact searchable dropdown: list hidden until opened, Continue disabled until a choice.
            ->assertSee('role="combobox"', false)
            ->assertSee('<ul id="company-options" class="nree-combo-list" role="listbox" aria-labelledby="company-label" hidden', false)
            ->assertSee('data-id="'.$company->id.'"', false)
            ->assertSee('<button type="submit" disabled data-company-continue>Continue</button>', false);
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');
        $this->get('/company')->assertOk()->assertSee('<small>Current</small>', false);

        $this->getJson('/api/company/context')->assertOk()
            ->assertJson(['company_id' => $company->id, 'can_switch_company' => false]);
    }

    public function test_regular_login_continues_to_company_selection_without_a_company(): void
    {
        $company = $this->company('Synthetic Login');
        $user = $this->member($company);

        $this->withSession([CompanyContext::SESSION_KEY => $company->id])
            ->post('/login', ['email' => $user->email, 'password' => 'synthetic-passphrase-1'])
            ->assertRedirect('/company');

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session(CompanyContext::SESSION_KEY));
    }

    public function test_switching_between_authorized_companies(): void
    {
        $north = $this->company('Synthetic North');
        $south = $this->company('Synthetic South');
        $this->actingAs($this->member($north, $south));

        $this->get('/company')->assertOk()->assertSee($north->company_name)->assertSee($south->company_name)->assertSee('2 authorized companies');

        $this->post('/company', ['company_id' => $north->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJson(['company_id' => $north->id, 'can_switch_company' => true]);

        $this->post('/company', ['company_id' => $south->id])->assertRedirect('/session');
        $this->getJson('/api/company/context')->assertOk()->assertJson(['company_id' => $south->id, 'company_name' => $south->company_name]);
    }

    public function test_unauthorized_inactive_and_withdrawn_companies_cannot_be_listed_or_selected(): void
    {
        $own = $this->company('Synthetic Own');
        $foreign = $this->company('Synthetic Foreign');
        $withdrawn = $this->company('Synthetic Withdrawn', 'withdrawn');
        $inactive = $this->company('Synthetic Inactive Membership');
        $user = $this->member($own, $withdrawn);
        CompanyMembership::query()->create([
            'user_id' => $user->id, 'company_id' => $inactive->id, 'status' => 'inactive',
            'can_manage_employees' => true, 'can_manage_organization_masters' => false,
        ]);
        $this->actingAs($user);

        $this->get('/company')->assertOk()->assertSee($own->company_name)
            ->assertDontSee($foreign->company_name)->assertDontSee($withdrawn->company_name)->assertDontSee($inactive->company_name)
            ->assertSee('1 authorized company');

        foreach ([$foreign, $withdrawn, $inactive] as $refused) {
            $this->from('/company')->post('/company', ['company_id' => $refused->id])
                ->assertRedirect('/company')->assertSessionHasErrors('company_id');
            $this->assertNull(session(CompanyContext::SESSION_KEY));
        }

        // A stale selection of a company that is no longer authorized is dropped, not used.
        $this->withSession([CompanyContext::SESSION_KEY => $withdrawn->id])
            ->getJson('/api/company/context')->assertStatus(403);
        $this->assertNull(session(CompanyContext::SESSION_KEY));
    }

    public function test_logout_clears_the_selected_company(): void
    {
        $company = $this->company('Synthetic Logout');
        $this->actingAs($this->member($company));
        $this->post('/company', ['company_id' => $company->id])->assertRedirect('/session');

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->getJson('/api/company/context')->assertStatus(401);
    }
}
