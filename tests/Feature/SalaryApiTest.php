<?php

namespace Tests\Feature;

use App\Http\Requests\SalaryRequest;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M1b-2C API tests for the salary structure and salary assignment
 * endpoints: authentication, the company-scoped manage_salary_structure grant,
 * company isolation, request shape, response contracts and safe errors. The
 * registry behaviour itself is covered by SalaryStructureRegistryTest and
 * SalaryAssignmentRegistryTest and is not repeated here.
 *
 * PAY-M1b-2D-F1 adds the strict request contract (D-2D-1 to D-2D-4).
 *
 * NOT VERIFIED: authored at Gates PAY-M1b-2C and PAY-M1b-2D-F1 and not run. They need a
 * separately authorized test gate on proedge_new_hrms_test. Synthetic
 * companies only; every test runs in a rolled-back transaction.
 */
class SalaryApiTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    /** ATT-FIX-01B2: these tests record their own employment episodes. */
    protected function syntheticEmploymentEpisodes(): bool
    {
        return false;
    }

    private const ULID = '01KZZZZZZZZZZZZZZZZZZZZZZZ';

    public function test_every_salary_endpoint_requires_authentication(): void
    {
        foreach ($this->endpoints() as [$method, $uri]) {
            $this->json($method, $uri, [])->assertUnauthorized();
        }
    }

    public function test_members_without_the_salary_grant_are_forbidden_for_reads_and_writes(): void
    {
        $company = $this->company('Synthetic API No Grant');
        $user = $this->signInFor($company, true);
        // Another action grant in the same company does not authorize salary access.
        $this->grant($user, $company, AttendancePayrollActionGrant::CONSUME_HANDOFF);

        foreach ($this->endpoints() as [$method, $uri]) {
            $this->json($method, $uri, ['reason' => 'Synthetic'])
                ->assertForbidden()
                ->assertJsonPath('action', AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE);
        }
        $this->assertSame(0, PaySubcategory::query()->where('company_id', $company->id)->count());
    }

    public function test_a_grant_in_another_company_does_not_authorize_the_active_company(): void
    {
        $active = $this->company('Synthetic API Active');
        $other = $this->company('Synthetic API Granted Elsewhere');
        $user = $this->signInFor($active, false);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $other->id, 'status' => 'active', 'can_manage_employees' => false]);
        $this->grant($user, $other, AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE);
        $this->withSession([CompanyContext::SESSION_KEY => $active->id]);

        $this->getJson('/api/payroll/components')->assertForbidden();
        $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'FIXED', 'name' => 'Synthetic'])->assertForbidden();
        $this->assertSame(0, PaySubcategory::query()->whereIn('company_id', [$active->id, $other->id])->count());
    }

    public function test_subcategories_and_components_can_be_listed_created_updated_and_deactivated(): void
    {
        $f = $this->fixture('Synthetic API Structure');

        $subcategory = $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'ALLOWANCES', 'name' => 'Synthetic allowances', 'display_order' => 2])
            ->assertCreated()
            ->assertJsonPath('kind', 'earning')
            ->assertJsonPath('code', 'ALLOWANCES')
            ->assertJsonPath('active', true)
            ->assertJsonPath('deactivated_at', null);
        $this->assertSame(['id', 'kind', 'code', 'name', 'display_order', 'active', 'deactivated_at'], array_keys($subcategory->json()));
        $this->getJson('/api/payroll/subcategories')->assertOk()->assertJsonFragment(['code' => 'ALLOWANCES']);

        $component = $this->postJson('/api/payroll/components', [
            'subcategory_id' => $subcategory->json('id'), 'code' => 'TRANSPORT', 'name' => 'Synthetic transport', 'purpose' => 'allowance', 'calculation' => 'prorated_by_payable_days',
        ])->assertCreated()
            ->assertJsonPath('kind', PayComponent::KIND_EARNING)
            ->assertJsonPath('payroll_usage', PayComponent::USAGE_RECURRING_SALARY)
            ->assertJsonPath('subcategory_code', 'ALLOWANCES');
        $id = $component->json('id');

        $this->getJson('/api/payroll/components')->assertOk()->assertJsonFragment(['code' => 'TRANSPORT'])->assertJsonFragment(['purpose' => 'fixed_pay']);
        $this->patchJson('/api/payroll/components/'.$id, ['name' => 'Synthetic travel', 'display_order' => 4])
            ->assertOk()->assertJsonPath('name', 'Synthetic travel')->assertJsonPath('display_order', 4);
        foreach (['code' => 'OTHER', 'kind' => 'deduction', 'purpose' => 'bonus', 'calculation' => 'fixed_monthly', 'subcategory_id' => $subcategory->json('id')] as $field => $value) {
            $this->patchJson('/api/payroll/components/'.$id, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->rawJson('POST', '/api/payroll/components/'.$id.'/deactivate', '{}')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson('/api/payroll/components/'.$id.'/deactivate', ['reason' => 'Synthetic retirement'])->assertOk()->assertJsonPath('active', false);
        $this->postJson('/api/payroll/components/'.$id.'/deactivate', ['reason' => 'Synthetic again'])->assertUnprocessable()->assertJsonValidationErrors(['head_id']);
        $this->postJson('/api/payroll/subcategories/'.$subcategory->json('id').'/deactivate', ['reason' => 'Synthetic retirement'])->assertOk()->assertJsonPath('active', false);

        $this->assertSame(1, AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_PAY_COMPONENT_DEACTIVATED)->count());
        $this->assertSame('Synthetic travel', PayComponent::query()->findOrFail($id)->name);
    }

    public function test_client_supplied_company_protected_and_unknown_fields_are_refused(): void
    {
        $f = $this->fixture('Synthetic API Protected');
        $g = $this->fixture('Synthetic API Protected Other');
        $this->actAs($f['user'], $f['company']);

        $this->postJson('/api/payroll/subcategories', ['company_id' => $g['company']->id, 'kind' => 'earning', 'code' => 'FOREIGN', 'name' => 'Synthetic'])
            ->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        foreach (['kind' => 'deduction', 'payroll_usage' => 'classification_only', 'active' => false, 'created_by_user_id' => $f['user']->id] as $field => $value) {
            $this->postJson('/api/payroll/components', ['subcategory_id' => $f['fixed']->id, 'code' => 'PROTECTED', 'name' => 'Synthetic', 'purpose' => 'allowance', $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }
        $valid = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);
        foreach (['company_id' => $g['company']->id, 'version' => 1, 'line_count' => 1, 'previous_assignment_id' => self::ULID, 'source' => 'migration',
            'currency' => 'BDT', 'effective_to' => '2026-12-31', 'voided_at' => null] as $field => $value) {
            $this->postJson('/api/payroll/salary-assignments', $valid + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }
        // PAY-M1b-CFG-1: an unknown name is reported under the fixed "request" key, never by its own name.
        $this->postJson('/api/payroll/salary-assignments', $valid + ['unexpected' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertJsonMissingValidationErrors(['unexpected']);
        $withExtraLineKey = $valid;
        $withExtraLineKey['lines'][0]['payroll_usage'] = 'recurring_salary';
        $this->postJson('/api/payroll/salary-assignments', $withExtraLineKey)->assertUnprocessable()->assertJsonValidationErrors(['lines.0'])->assertJsonMissingValidationErrors(['lines.0.payroll_usage']);
        $this->getJson('/api/payroll/salary-assignments?employee_id='.$f['employee']->id.'&company_id='.$g['company']->id)
            ->assertUnprocessable()->assertJsonValidationErrors(['company_id']);

        $this->assertSame(0, EmployeeSalaryAssignment::query()->whereIn('company_id', [$f['company']->id, $g['company']->id])->count());
        $this->assertSame(0, PaySubcategory::query()->where('company_id', $f['company']->id)->where('code', 'FOREIGN')->count());
        $this->assertSame(0, PaySubcategory::query()->where('company_id', $g['company']->id)->where('code', 'FOREIGN')->count());
    }

    public function test_identifiers_from_another_company_are_refused_and_leave_its_records_unchanged(): void
    {
        $f = $this->fixture('Synthetic API Isolation');
        $g = $this->fixture('Synthetic API Isolation Other');
        $this->actAs($g['user'], $g['company']);
        $foreign = $this->postJson('/api/payroll/salary-assignments', $this->payload($g, '2026-01-01', [[$g['basic'], '100']], null))->assertCreated();

        $this->actAs($f['user'], $f['company']);
        $this->getJson('/api/payroll/salary-assignments?employee_id='.$g['employee']->id)->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->getJson('/api/payroll/salary-assignments/valid-on?employee_id='.$g['employee']->id.'&date=2026-01-15')->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->postJson('/api/payroll/salary-assignments', ['employee_id' => $g['employee']->id] + $this->payload($f, '2026-02-01', [[$f['basic'], '100']], null))
            ->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-02-01', [[$g['basic'], '100']], null))
            ->assertUnprocessable()->assertJsonValidationErrors(['lines']);
        $this->postJson('/api/payroll/salary-assignments/'.$foreign->json('id').'/void', ['reason' => 'Synthetic', 'expected_latest_version' => 1, 'expected_latest_state' => 'current'])
            ->assertUnprocessable()->assertJsonValidationErrors(['assignment_id']);
        $this->patchJson('/api/payroll/components/'.$g['basic']->id, ['name' => 'Synthetic takeover'])->assertUnprocessable()->assertJsonValidationErrors(['head_id']);
        $this->postJson('/api/payroll/components/'.$g['basic']->id.'/deactivate', ['reason' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['head_id']);
        $this->postJson('/api/payroll/subcategories/'.$g['fixed']->id.'/deactivate', ['reason' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['subcategory_id']);
        $this->getJson('/api/payroll/components')->assertOk()->assertJsonMissing(['id' => $g['basic']->id]);

        $this->assertNull(EmployeeSalaryAssignment::query()->findOrFail($foreign->json('id'))->voided_at);
        $this->assertSame([true, 'Synthetic BASIC'], [$g['basic']->refresh()->active, $g['basic']->name]);
        $this->assertTrue($g['fixed']->refresh()->active);
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_initial_assignment_and_revision_return_exact_decimal_strings_and_inclusive_dates(): void
    {
        $f = $this->fixture('Synthetic API Revision');

        $v1 = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-01-01', [[$f['basic'], '15000.5'], [$f['house'], '999999999999.99']], null))
            ->assertCreated()
            ->assertJsonPath('version', 1)
            ->assertJsonPath('state', 'current')
            ->assertJsonPath('effective_from_inclusive', '2026-01-01')
            ->assertJsonPath('effective_until_inclusive', null);
        $this->assertStringContainsString('"monthly_amount":"15000.50"', $v1->getContent());
        $this->assertStringContainsString('"monthly_amount":"999999999999.99"', $v1->getContent());
        $this->assertArrayNotHasKey('effective_to', $v1->json());
        $this->assertArrayNotHasKey('company_id', $v1->json());
        $this->assertArrayNotHasKey('created_by_user_id', $v1->json());

        $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-03-01', [[$f['basic'], '16000.00'], [$f['house'], '7500']], 1))
            ->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('previous_assignment_id', $v1->json('id'));

        $history = $this->getJson('/api/payroll/salary-assignments?employee_id='.$f['employee']->id)
            ->assertOk()
            ->assertJsonPath('latest_version', 2)
            ->assertJsonPath('data.0.state', 'closed')
            ->assertJsonPath('data.0.effective_until_inclusive', '2026-02-28')
            ->assertJsonPath('data.1.state', 'current');
        $this->assertStringContainsString('"monthly_amount":"7500.00"', $history->getContent());

        // A JSON number is never accepted as an amount.
        foreach ([1500.5, 1500, '1500.555', '1e3', '-1'] as $bad) {
            $payload = $this->payload($f, '2026-05-01', [[$f['basic'], '100']], 2);
            $payload['lines'][0]['monthly_amount'] = $bad;
            $this->postJson('/api/payroll/salary-assignments', $payload)->assertUnprocessable()->assertJsonValidationErrors(['lines.0.monthly_amount']);
        }
        $this->postJson('/api/payroll/salary-assignments', array_diff_key($this->payload($f, '2026-05-01', [[$f['basic'], '100']], 2), ['expected_latest_version' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_version']);
        $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-02-30', [[$f['basic'], '100']], 2))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from_inclusive']);
        $this->assertSame(2, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_a_stale_expected_version_returns_a_safe_conflict_and_writes_nothing(): void
    {
        $f = $this->fixture('Synthetic API Conflict');
        $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-01-01', [[$f['basic'], '12345.67']], null))->assertCreated();

        foreach ([null, 2] as $stale) {
            $response = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-03-01', [[$f['basic'], '23456.78']], $stale))
                ->assertStatus(409)
                ->assertJsonPath('message', 'The salary assignment changed since it was loaded. Reload and try again.');
            $this->assertSafe($response, ['12345.67', '23456.78']);
        }

        $refused = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2025-12-01', [[$f['basic'], '23456.78']], 1))->assertUnprocessable();
        $this->assertSafe($refused, ['12345.67', '23456.78']);
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_void_and_explicit_reactivation_keep_history_immutable_and_distinguishable(): void
    {
        $f = $this->fixture('Synthetic API Void');
        $v1 = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '50.5']], null))->assertCreated();
        $v2 = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1))->assertCreated();

        $this->postJson('/api/payroll/salary-assignments/'.$v2->json('id').'/void', ['expected_latest_version' => 2, 'expected_latest_state' => 'current'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->postJson('/api/payroll/salary-assignments/'.$v2->json('id').'/void', ['reason' => 'Synthetic'])->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_version', 'expected_latest_state']);
        $this->postJson('/api/payroll/salary-assignments/'.$v2->json('id').'/void', ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current'])
            ->assertOk()->assertJsonPath('state', 'voided')->assertJsonPath('void_reason', 'Synthetic entry error');

        // The predecessor is not reopened by the void.
        $this->getJson('/api/payroll/salary-assignments?employee_id='.$f['employee']->id)
            ->assertOk()->assertJsonPath('data.0.state', 'closed')->assertJsonPath('data.0.effective_until_inclusive', '2026-02-28')->assertJsonPath('data.1.state', 'voided');

        $restore = [
            'employee_id' => $f['employee']->id,
            'restore_from_assignment_id' => $v1->json('id'),
            'effective_from_inclusive' => '2026-03-01',
            'reason' => 'Synthetic restoration',
            'expected_latest_version' => 2,
            'expected_latest_state' => 'voided',
            'lines' => [['pay_component_id' => $f['basic']->id, 'monthly_amount' => '100.00'], ['pay_component_id' => $f['house']->id, 'monthly_amount' => '50.50']],
        ];
        $this->postJson('/api/payroll/salary-assignments/reactivate', array_diff_key($restore, ['restore_from_assignment_id' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors(['restore_from_assignment_id']);
        $modified = $restore;
        $modified['lines'][1]['monthly_amount'] = '60.00';
        $this->postJson('/api/payroll/salary-assignments/reactivate', $modified)->assertUnprocessable()->assertJsonValidationErrors(['lines']);

        $this->postJson('/api/payroll/salary-assignments/reactivate', $restore)
            ->assertCreated()->assertJsonPath('version', 3)->assertJsonPath('previous_assignment_id', $v1->json('id'))->assertJsonPath('state', 'current');
        $this->assertSame(1, AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_REACTIVATED)->count());
        $this->assertSame(3, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_the_validity_lookup_reports_assignment_validity_only(): void
    {
        $f = $this->fixture('Synthetic API Validity', '2026-01-01', '2026-06-30');
        $v1 = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null))->assertCreated();
        $uri = '/api/payroll/salary-assignments/valid-on?employee_id='.$f['employee']->id.'&date=';

        $this->getJson($uri.'2025-12-31')->assertOk()->assertJsonPath('assignment', null);
        // After the last working date the version is still valid; employment and payroll eligibility are not checked here.
        $this->getJson($uri.'2026-07-15')
            ->assertOk()
            ->assertJsonPath('meaning', 'assignment_validity_only')
            ->assertJsonPath('employment_or_payroll_eligibility_checked', false)
            ->assertJsonPath('assignment.id', $v1->json('id'));
        $this->getJson($uri.'2026-02-30')->assertUnprocessable()->assertJsonValidationErrors(['date']);
        $this->getJson('/api/payroll/salary-assignments/valid-on?employee_id='.$f['employee']->id)->assertUnprocessable()->assertJsonValidationErrors(['date']);
    }

    // PAY-M1b-2D-F1: strict request contract (D-2D-1 to D-2D-4). Raw JSON is sent where the JSON type matters.

    public function test_protected_and_unknown_fields_are_refused_whatever_their_value(): void
    {
        $f = $this->fixture('Synthetic API Strict Fields');
        $valid = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);

        foreach ([null, '', [], false, 0] as $empty) {
            $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'STRICT', 'name' => 'Synthetic', 'company_id' => $empty])
                ->assertUnprocessable()->assertJsonValidationErrors(['company_id' => 'set by the system']);
            $this->patchJson('/api/payroll/components/'.$f['basic']->id, ['name' => 'Synthetic renamed', 'kind' => $empty])
                ->assertUnprocessable()->assertJsonValidationErrors(['kind' => 'set by the system']);
            $this->postJson('/api/payroll/salary-assignments', $valid + ['voided_at' => $empty, 'unexpected' => $empty])
                ->assertUnprocessable()->assertJsonValidationErrors(['voided_at' => 'set by the system', 'request' => 'cannot be supplied']);
            $nested = $valid;
            $nested['lines'][0] += ['salary_assignment_id' => $empty, 'note' => $empty];
            $this->postJson('/api/payroll/salary-assignments', $nested)
                ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.salary_assignment_id' => 'set by the system', 'lines.0' => 'only a salary head']);
        }
        $this->rawJson('POST', '/api/payroll/salary-assignments', str_replace('"lines":[', '"lines":{"0":', substr(json_encode($valid, JSON_THROW_ON_ERROR), 0, -2)).'}}')
            ->assertUnprocessable()->assertJsonValidationErrors(['lines']);
        $this->getJson('/api/payroll/salary-assignments?employee_id='.$f['employee']->id.'&company_id=')->assertUnprocessable()->assertJsonValidationErrors(['company_id']);
        $this->getJson('/api/payroll/components?unexpected=')->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertJsonMissingValidationErrors(['unexpected']);
        $this->getJson('/api/payroll/subcategories?company_id='.$f['company']->id)->assertUnprocessable()->assertJsonValidationErrors(['company_id']);

        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame(0, PaySubcategory::query()->where('company_id', $f['company']->id)->where('code', 'STRICT')->count());
        $this->assertSame('Synthetic BASIC', $f['basic']->refresh()->name);
    }

    public function test_expected_latest_version_accepts_only_explicit_null_or_a_positive_json_integer(): void
    {
        $f = $this->fixture('Synthetic API Version Types');
        $uri = '/api/payroll/salary-assignments';
        $initial = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);

        foreach (['""', '" "', '"1"', '1.0', '1.5', 'true', 'false', '0', '-1', '[]', '{}'] as $raw) {
            $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_version' => $raw]))
                ->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_version']);
        }
        $this->postJson($uri, array_diff_key($initial, ['expected_latest_version' => true]))->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_version']);
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());

        // Explicit null is the initial-assignment value; it does not bypass the registry's version rules afterwards.
        $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_version' => 'null']))->assertCreated()->assertJsonPath('version', 1);
        $revision = $this->payload($f, '2026-03-01', [[$f['basic'], '200']], null);
        $this->rawJson('POST', $uri, $this->withRaw($revision, ['expected_latest_version' => '"1"']))->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_version']);
        foreach ([['null', 'null'], ['2', '"current"']] as [$stale, $state]) {
            $this->rawJson('POST', $uri, $this->withRaw($revision, ['expected_latest_version' => $stale, 'expected_latest_state' => $state]))
                ->assertStatus(409)->assertExactJson(['message' => 'The salary assignment changed since it was loaded. Reload and try again.']);
        }
        $this->rawJson('POST', $uri, $this->withRaw($revision, ['expected_latest_version' => '1', 'expected_latest_state' => '"current"']))->assertCreated()->assertJsonPath('version', 2);
        $this->assertSame(2, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    /** D-C03B: expected_latest_state is required, strict, consistent with the version and compared with the latest version. */
    public function test_expected_latest_state_is_required_strict_and_detects_a_void(): void
    {
        $f = $this->fixture('Synthetic API Expected State');
        $uri = '/api/payroll/salary-assignments';
        $history = '/api/payroll/salary-assignments?employee_id='.$f['employee']->id;
        $initial = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);

        $this->postJson($uri, array_diff_key($initial, ['expected_latest_state' => true]))->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_state']);
        foreach (['"CURRENT"', '" current"', '""', '"superseded"', '1', 'true', '[]'] as $raw) {
            $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_state' => $raw]))
                ->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_state']);
        }
        // Inconsistent combinations.
        $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_state' => '"current"']))->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_state']);
        $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_version' => '1', 'expected_latest_state' => 'null']))->assertUnprocessable()->assertJsonValidationErrors(['expected_latest_state']);
        $this->getJson($history)->assertOk()->assertJsonPath('latest_version', null)->assertJsonPath('latest_state', null);

        $v1 = $this->rawJson('POST', $uri, $this->withRaw($initial, ['expected_latest_version' => 'null', 'expected_latest_state' => 'null']))->assertCreated();
        $this->getJson($history)->assertOk()->assertJsonPath('latest_version', 1)->assertJsonPath('latest_state', 'current');
        $this->postJson('/api/payroll/salary-assignments/'.$v1->json('id').'/void', ['reason' => 'Synthetic entry error', 'expected_latest_version' => 1, 'expected_latest_state' => 'current'])->assertOk();
        $this->getJson($history)->assertOk()->assertJsonPath('latest_version', 1)->assertJsonPath('latest_state', 'voided');
        $audits = AuditEvent::query()->where('company_id', $f['company']->id)->count();

        // A revision prepared before the void: right version, stale state.
        $stale = $this->postJson($uri, $this->payload($f, '2026-03-01', [[$f['basic'], '23456.78']], 1, 'current'))
            ->assertStatus(409)->assertExactJson(['message' => 'The salary assignment changed since it was loaded. Reload and try again.']);
        $this->assertSafe($stale, ['23456.78']);
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame($audits, AuditEvent::query()->where('company_id', $f['company']->id)->count());

        // The deliberate replacement after reloading: a new version with no predecessor.
        $this->postJson($uri, $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1, 'voided'))
            ->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('previous_assignment_id', null)->assertJsonPath('state', 'current');
        $this->getJson($history)->assertOk()->assertJsonPath('latest_version', 2)->assertJsonPath('latest_state', 'current')->assertJsonPath('data.0.state', 'voided');
    }

    /**
     * PAY-M1b-CFG-1 (SEC-B): client-controlled field names and submitted values are never reflected. Every request is
     * authenticated, authorized and well-formed JSON, so each one reaches the validation branch.
     */
    public function test_client_controlled_field_names_and_values_are_never_reflected(): void
    {
        $f = $this->fixture('Synthetic API No Reflection');
        $v1 = $this->postJson('/api/payroll/salary-assignments', $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null))->assertCreated();
        $unknown = ['zq_marker_field' => 'zqvaluemarker', 'Zq Marker Key!' => 'zqvaluemarker'];
        $line = ['pay_component_id' => $f['basic']->id, 'monthly_amount' => '987654.32', 'zq_line_marker' => 'zqvaluemarker'];
        $assignment = ['employee_id' => $f['employee']->id, 'employment_episode_id' => $f['episode']->id, 'effective_from_inclusive' => '2026-02-30',
            'reason' => 'zqreasonmarker', 'expected_latest_version' => 1, 'expected_latest_state' => 'current', 'lines' => [$line]];
        $cases = [
            ['POST', '/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'zqcodemarker', 'name' => 'zqnamemarker'], []],
            ['POST', '/api/payroll/subcategories/'.$f['fixed']->id.'/deactivate', ['reason' => 'zqreasonmarker'], []],
            // PAY-M1c-3A-T: the subcategory correction endpoint (valid target, authorized, reaches validation).
            ['PATCH', '/api/payroll/subcategories/'.$f['fixed']->id, ['name' => 'zqnamemarker', 'display_order' => 2], []],
            ['POST', '/api/payroll/components', ['subcategory_id' => 'zqidmarker', 'code' => 'zqcodemarker', 'name' => 'zqnamemarker', 'purpose' => 'zqpurposemarker'], ['subcategory_id']],
            ['PATCH', '/api/payroll/components/'.$f['basic']->id, ['name' => 'zqnamemarker'], []],
            ['POST', '/api/payroll/components/'.$f['basic']->id.'/deactivate', ['reason' => 'zqreasonmarker'], []],
            ['POST', '/api/payroll/salary-assignments', $assignment, ['effective_from_inclusive', 'lines.0']],
            ['POST', '/api/payroll/salary-assignments/reactivate', array_diff_key($assignment, ['employment_episode_id' => true]) + ['restore_from_assignment_id' => 'zqidmarker'], ['restore_from_assignment_id', 'lines.0']],
            ['POST', '/api/payroll/salary-assignments/'.$v1->json('id').'/void', ['reason' => 'zqreasonmarker', 'expected_latest_version' => 1, 'expected_latest_state' => 'current'], []],
        ];

        foreach ($cases as [$method, $uri, $body, $fieldErrors]) {
            $response = $this->json($method, $uri, $body + $unknown)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_merge(['request'], $fieldErrors));
            $this->assertStringNotContainsStringIgnoringCase('zq', (string) $response->getContent(), $method.' '.$uri);
            $this->assertStringNotContainsString('987654', (string) $response->getContent(), $method.' '.$uri);
        }
        // GET endpoints: unknown query names are folded the same way.
        $this->getJson('/api/payroll/salary-assignments?employee_id='.$f['employee']->id.'&Zq_Query_Marker=zqvaluemarker')
            ->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertDontSee('zq', false);
        // PAY-M1c-3B: the company-wide status report (authorized, valid date and search, reaches validation).
        $this->getJson('/api/payroll/salary-assignments/status?as_of=2026-06-15&search=zqsearchmarker&Zq_Query_Marker=zqvaluemarker')
            ->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertDontSee('zq', false);

        // Nothing was written by the refused requests.
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame([true, 'Synthetic BASIC'], [$f['basic']->refresh()->active, $f['basic']->name]);
        $this->assertSame([true, 'Synthetic FIXED_SALARY', 0], [$f['fixed']->refresh()->active, $f['fixed']->name, $f['fixed']->display_order]);
        $this->assertSame(0, AuditEvent::query()->where('subject_id', $f['fixed']->id)->whereIn('action_kind', [AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED, AuditEvent::ACTION_PAY_SUBCATEGORY_DEACTIVATED])->count());
    }

    /** PAY-M1c-3A (D-M1c-01): PATCH /api/payroll/subcategories/{subcategory} corrects name and display order only. */
    public function test_subcategory_name_and_display_order_can_be_corrected_through_the_api(): void
    {
        $f = $this->fixture('Synthetic API Subcategory Correction');
        $g = $this->fixture('Synthetic API Subcategory Correction Other');
        $this->actAs($f['user'], $f['company']);
        $uri = '/api/payroll/subcategories/'.$f['fixed']->id;

        $this->patchJson($uri, ['name' => '  Synthetic fixed salary  ', 'display_order' => 3])
            ->assertOk()
            ->assertJsonPath('id', $f['fixed']->id)->assertJsonPath('name', 'Synthetic fixed salary')->assertJsonPath('display_order', 3)
            ->assertJsonPath('code', 'FIXED_SALARY')->assertJsonPath('kind', 'earning')->assertJsonPath('active', true);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $f['fixed']->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED)->count());
        // The salary head under it keeps its link.
        $this->assertSame($f['fixed']->id, $f['basic']->refresh()->subcategory_id);

        // Protected fields are refused by presence, whatever their value; unknown names are not reflected.
        foreach (['kind' => null, 'code' => '', 'active' => false, 'company_id' => $g['company']->id, 'deactivated_at' => null] as $field => $value) {
            $this->patchJson($uri, ['name' => 'Synthetic other', $field => $value])->assertUnprocessable()->assertJsonValidationErrors([$field => 'set by the system']);
        }
        $this->patchJson($uri, ['name' => 'Synthetic other', 'zq_unknown_marker' => 'zqvalue'])
            ->assertUnprocessable()->assertJsonValidationErrors(['request'])->assertDontSee('zq', false);
        $this->patchJson($uri, ['name' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->patchJson($uri, ['display_order' => -1])->assertUnprocessable()->assertJsonValidationErrors(['display_order']);
        $this->rawJson('PATCH', $uri, '{}')->assertUnprocessable()->assertJsonValidationErrors(['request']);
        // JSON-only mutation contract.
        $this->rawJson('PATCH', $uri, 'name=Synthetic', 'application/x-www-form-urlencoded')->assertStatus(415);
        $this->rawJson('PATCH', $uri.'?name=Other', '{"name":"Synthetic"}')->assertUnprocessable()->assertJsonValidationErrors(['query']);
        $this->patchJson('/api/payroll/subcategories/not-a-ulid', ['name' => 'Synthetic'])->assertNotFound()->assertExactJson(['message' => 'The requested salary record or endpoint was not found.']);
        // Another company's subcategory is refused and unchanged.
        $this->patchJson('/api/payroll/subcategories/'.$g['fixed']->id, ['name' => 'Hijacked'])->assertUnprocessable()->assertJsonValidationErrors(['subcategory_id']);
        $this->assertSame('Synthetic FIXED_SALARY', $g['fixed']->refresh()->name);

        // An inactive subcategory can be corrected and stays inactive.
        $this->postJson('/api/payroll/subcategories/'.$f['fixed']->id.'/deactivate', ['reason' => 'Synthetic retirement'])->assertOk()->assertJsonPath('active', false);
        $this->patchJson($uri, ['display_order' => 9])->assertOk()->assertJsonPath('display_order', 9)->assertJsonPath('active', false);
        $this->assertSame(['Synthetic fixed salary', 9, false], [$f['fixed']->refresh()->name, $f['fixed']->display_order, $f['fixed']->active]);
        $this->assertSame(2, AuditEvent::query()->where('subject_id', $f['fixed']->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED)->count());
    }

    public function test_mutation_endpoints_accept_only_a_json_object_body_without_query_parameters(): void
    {
        // Authentication and the grant are still checked before the body.
        $this->rawJson('POST', '/api/payroll/subcategories', '{"kind":')->assertUnauthorized();
        $this->signInFor($this->company('Synthetic API Body No Grant'), false);
        $this->rawJson('POST', '/api/payroll/subcategories', '{"kind":')->assertForbidden();

        $f = $this->fixture('Synthetic API JSON Only');
        $component = '/api/payroll/components/'.$f['basic']->id;
        $deactivate = $component.'/deactivate';

        $this->withHeaders(['Accept' => 'application/json'])->post($deactivate, ['reason' => 'Synthetic form'])
            ->assertStatus(415)->assertExactJson(['message' => SalaryRequest::JSON_REQUIRED]);
        $this->rawJson('POST', $deactivate, '{"reason":"Synthetic"}', 'text/plain')->assertStatus(415);
        $this->rawJson('POST', $deactivate, "--x\r\nContent-Disposition: form-data; name=\"reason\"\r\n\r\nSynthetic\r\n--x--\r\n", 'multipart/form-data; boundary=x')->assertStatus(415);
        $this->rawJson('PATCH', $component, 'name=Synthetic', 'application/x-www-form-urlencoded')->assertStatus(415);

        foreach (['', '{"reason":', '[]', '[{"reason":"Synthetic"}]', '"Synthetic"', 'null', '42'] as $body) {
            $this->rawJson('POST', $deactivate, $body)->assertStatus(400)->assertExactJson(['message' => SalaryRequest::MALFORMED_JSON]);
        }

        // Query parameters are refused on mutations, also when empty or repeating a body field.
        $this->rawJson('POST', $deactivate.'?reason=Synthetic', '{"reason":"Synthetic"}')->assertUnprocessable()->assertJsonValidationErrors(['query']);
        $this->rawJson('POST', $deactivate.'?flag=', '{"reason":"Synthetic"}')->assertUnprocessable()->assertJsonValidationErrors(['query']);
        $this->rawJson('PATCH', $component.'?name=Other', '{"name":"Synthetic"}')->assertUnprocessable()->assertJsonValidationErrors(['query']);
        $withoutEmployee = array_diff_key($this->payload($f, '2026-01-01', [[$f['basic'], '100']], null), ['employee_id' => true]);
        $this->rawJson('POST', '/api/payroll/salary-assignments?employee_id='.$f['employee']->id, json_encode($withoutEmployee, JSON_THROW_ON_ERROR))
            ->assertUnprocessable()->assertJsonValidationErrors(['query', 'employee_id']);

        $this->assertSame([true, 'Synthetic BASIC'], [$f['basic']->refresh()->active, $f['basic']->name]);
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());

        // The route identifier stays in the path.
        $this->rawJson('POST', $deactivate, '{"reason":"Synthetic JSON"}')->assertOk()->assertJsonPath('id', $f['basic']->id)->assertJsonPath('active', false);
    }

    public function test_salary_amounts_must_be_exact_json_decimal_strings(): void
    {
        $f = $this->fixture('Synthetic API Amount Strings');
        $uri = '/api/payroll/salary-assignments';
        $template = $this->payload($f, '2026-01-01', [[$f['basic'], '__AMOUNT__']], null);

        foreach (['" 100"', '"100 "', '"100\n"', '"\t100"', '""', '"1e3"', '"100.555"', '"+100"', '"-1"', '"1,000"', '100', '100.50', '0', 'null', 'true'] as $raw) {
            $response = $this->rawJson('POST', $uri, str_replace('"__AMOUNT__"', $raw, json_encode($template, JSON_THROW_ON_ERROR)))
                ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.monthly_amount']);
            $this->assertSafe($response, ['100.555', '100.50', '1e3', '1,000']);
        }
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());

        $created = $this->postJson($uri, $this->payload($f, '2026-01-01', [[$f['basic'], '100.5'], [$f['house'], '0']], null))->assertCreated();
        $this->assertStringContainsString('"monthly_amount":"100.50"', (string) $created->getContent());
        $this->assertStringContainsString('"monthly_amount":"0.00"', (string) $created->getContent());
    }

    public function test_names_and_reasons_are_trimmed_and_whitespace_only_reasons_are_refused(): void
    {
        $f = $this->fixture('Synthetic API Trimming');

        $this->postJson('/api/payroll/subcategories', ['kind' => 'earning', 'code' => 'PADDED', 'name' => '  Synthetic padded  '])
            ->assertCreated()->assertJsonPath('name', 'Synthetic padded');
        $assignment = $this->postJson('/api/payroll/salary-assignments', ['reason' => '  Synthetic padded reason  '] + $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null))
            ->assertCreated()->assertJsonPath('reason', 'Synthetic padded reason');
        $void = '/api/payroll/salary-assignments/'.$assignment->json('id').'/void';

        foreach (['   ', "\t\n", ''] as $blank) {
            $this->postJson($void, ['reason' => $blank, 'expected_latest_version' => 1, 'expected_latest_state' => 'current'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
            $this->postJson('/api/payroll/components/'.$f['basic']->id.'/deactivate', ['reason' => $blank])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        }
        $this->assertTrue($f['basic']->refresh()->active);

        $this->postJson($void, ['reason' => '  Synthetic entry error  ', 'expected_latest_version' => 1, 'expected_latest_state' => 'current'])
            ->assertOk()->assertJsonPath('state', 'voided')->assertJsonPath('void_reason', 'Synthetic entry error');
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function endpoints(): array
    {
        return [
            ['GET', '/api/payroll/subcategories'],
            ['POST', '/api/payroll/subcategories'],
            ['POST', '/api/payroll/subcategories/'.self::ULID.'/deactivate'],
            ['PATCH', '/api/payroll/subcategories/'.self::ULID],
            ['GET', '/api/payroll/components'],
            ['POST', '/api/payroll/components'],
            ['PATCH', '/api/payroll/components/'.self::ULID],
            ['POST', '/api/payroll/components/'.self::ULID.'/deactivate'],
            ['GET', '/api/payroll/salary-assignments?employee_id='.self::ULID],
            ['GET', '/api/payroll/salary-assignments/valid-on?employee_id='.self::ULID.'&date=2026-01-01'],
            ['GET', '/api/payroll/salary-assignments/status?as_of=2026-01-01'],
            ['POST', '/api/payroll/salary-assignments'],
            ['POST', '/api/payroll/salary-assignments/reactivate'],
            ['POST', '/api/payroll/salary-assignments/'.self::ULID.'/void'],
        ];
    }

    /**
     * A signed-in user with the salary grant in a synthetic company, two employees with open episodes, and salary heads.
     *
     * @return array<string, mixed>
     */
    private function fixture(string $name, string $joining = '2026-01-01', ?string $lastWorking = null): array
    {
        $company = $this->company($name);
        $user = $this->signInFor($company, false);
        $this->grant($user, $company, AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE);
        $employee = $this->employee($company, strtoupper(Str::random(8)));
        $fixed = $this->subcategory($company, $user, 'FIXED_SALARY', PayComponent::KIND_EARNING);
        $allowances = $this->subcategory($company, $user, 'ALLOWANCE', PayComponent::KIND_EARNING);

        return [
            'company' => $company,
            'user' => $user,
            'employee' => $employee,
            'episode' => EmploymentEpisode::query()->create([
                'company_id' => $company->id,
                'employee_id' => $employee->id,
                'joining_date' => $joining,
                'last_working_date' => $lastWorking,
                'episode_status' => $lastWorking === null ? 'Open' : 'separated',
            ]),
            'fixed' => $fixed,
            'basic' => $this->payComponent($company, $user, $fixed, 'BASIC', 'fixed_pay'),
            'house' => $this->payComponent($company, $user, $allowances, 'HOUSE_RENT', 'allowance'),
        ];
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['company_name' => $name, 'status' => 'Active']);
    }

    private function grant(User $user, Company $company, string $action): void
    {
        AttendancePayrollActionGrant::query()->insert(['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action, 'authorized_at' => now()]);
    }

    private function subcategory(Company $company, User $user, string $code, string $kind): PaySubcategory
    {
        return PaySubcategory::query()->create([
            'company_id' => $company->id, 'kind' => $kind, 'code' => $code, 'name' => 'Synthetic '.$code, 'display_order' => 0, 'created_by_user_id' => $user->id,
        ]);
    }

    private function payComponent(Company $company, User $user, PaySubcategory $subcategory, string $code, string $purpose): PayComponent
    {
        [$kind, $usage] = PayComponent::PURPOSES[$purpose];

        return PayComponent::query()->create([
            'company_id' => $company->id, 'subcategory_id' => $subcategory->id, 'code' => $code, 'name' => 'Synthetic '.$code, 'kind' => $kind,
            'purpose' => $purpose, 'payroll_usage' => $usage, 'calculation' => PayComponent::CALCULATION_FIXED_MONTHLY, 'display_order' => 0,
            'created_by_user_id' => $user->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<array{0: PayComponent, 1: mixed}>  $lines
     * @return array<string, mixed>
     */
    private function payload(array $f, string $from, array $lines, ?int $expected, ?string $state = null): array
    {
        /** @var Employee $employee */
        $employee = $f['employee'];

        return [
            'employee_id' => $employee->id,
            'employment_episode_id' => $f['episode']->id,
            'effective_from_inclusive' => $from,
            'reason' => 'Synthetic salary change',
            'expected_latest_version' => $expected,
            // D-C03B: the usual expectation is null with no version, otherwise current; other states are passed explicitly.
            'expected_latest_state' => $state ?? ($expected === null ? null : 'current'),
            'lines' => array_map(fn (array $line): array => ['pay_component_id' => $line[0]->id, 'monthly_amount' => $line[1]], $lines),
        ];
    }

    /**
     * Sends the body exactly as given, so JSON types are not changed by a test helper.
     */
    private function rawJson(string $method, string $uri, string $body, string $contentType = 'application/json'): TestResponse
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    /**
     * JSON for the payload with the given fields set to raw JSON tokens (for example "1", 1.0, true or null).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $raw
     */
    private function withRaw(array $payload, array $raw): string
    {
        foreach (array_keys($raw) as $field) {
            $payload[$field] = '__RAW_'.$field.'__';
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($raw as $field => $token) {
            $json = str_replace('"__RAW_'.$field.'__"', $token, $json);
        }

        return $json;
    }

    /**
     * An error response names fields only: no amounts, SQL, bindings, SQLSTATE detail or constraint text.
     *
     * @param  list<string>  $amounts
     */
    private function assertSafe(TestResponse $response, array $amounts): void
    {
        $body = (string) $response->getContent();
        foreach ($amounts as $amount) {
            $this->assertStringNotContainsString($amount, $body);
        }
        foreach (['SQLSTATE', 'insert into', 'select ', 'DETAIL', 'employee_salary_assignment', 'bindings'] as $fragment) {
            $this->assertStringNotContainsStringIgnoringCase($fragment, $body);
        }
    }
}
