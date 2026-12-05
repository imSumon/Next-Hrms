<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmployeeSalaryAssignmentLine;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use App\Models\User;
use App\Payroll\SalaryAssignmentRegistry;
use App\Payroll\SalaryDatabaseErrors;
use App\Payroll\SalaryStructureRegistry;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M1b-2B service tests for SalaryAssignmentRegistry (decision document
 * sections 10, 18, 19 and 20: D-2A-1, D-2B-1, D-2B-2, D-2B-3).
 *
 * NOT VERIFIED: authored at Gate PAY-M1b-2B and not run. They need the PAY-M1a
 * and PAY-M1b-1 migrations (applied to proedge_new_hrms_test, batches 28 and
 * 29) and a separately authorized test gate. Synthetic companies only; every
 * test runs in a rolled-back transaction.
 */
class SalaryAssignmentRegistryTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    /** ATT-FIX-01B2: these tests record their own employment episodes. */
    protected function syntheticEmploymentEpisodes(): bool
    {
        return false;
    }

    public function test_initial_assignment_and_revision_close_the_predecessor_atomically_and_are_audited(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Revision');

        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '15000.50'], [$f['house'], '7500']], null));
        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '16000.00'], [$f['house'], '7500.00'], [$f['canteen'], '300']], 1));

        $v1->refresh();
        $this->assertSame([1, null, 2, '2026-01-01'], [$v1->version, $v1->previous_assignment_id, $v1->line_count, $v1->effective_from->toDateString()]);
        $this->assertSame('2026-03-01', $v1->effective_to?->toDateString());
        $this->assertSame('2026-02-28', $v1->effectiveUntilInclusive()?->toDateString());
        $this->assertSame($f['user']->id, $v1->closed_by_user_id);
        $this->assertSame([2, $v1->id, 3, null], [$v2->version, $v2->previous_assignment_id, $v2->line_count, $v2->effective_to]);
        $this->assertSame(['15000.50', '7500.00'], $this->amounts($v1, [$f['basic'], $f['house']]));
        $this->assertSame(['16000.00', '7500.00', '300.00'], $this->amounts($v2, [$f['basic'], $f['house'], $f['canteen']]));
        $this->assertSame([EmployeeSalaryAssignment::SOURCE_MANUAL, EmployeeSalaryAssignment::CURRENCY_BDT], [$v2->source, $v2->currency]);

        $created = AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_CREATED)->get();
        $this->assertEqualsCanonicalizing([$v1->id, $v2->id], $created->pluck('subject_id')->all());
        $superseded = AuditEvent::query()->where('company_id', $f['company']->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_SUPERSEDED)->sole();
        $this->assertSame([AuditEvent::SUBJECT_SALARY_ASSIGNMENT, $v1->id, $f['user']->id], [$superseded->subject_kind, $superseded->subject_id, $superseded->acting_user_id]);
        $this->assertSame(['2026-02-28', $v2->id, false], [$superseded->new_value['effective_until_inclusive'], $superseded->new_value['superseded_by_assignment_id'], $superseded->new_value['employment_episode_changed']]);
        $this->assertAuditHasNoAmounts($f['company'], ['15000.50', '15000.5', '16000', '7500', '300']);
    }

    public function test_history_and_active_on_are_scoped_and_use_inclusive_dates(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Lookup');
        $g = $this->salaryFixture('Synthetic SAR Lookup Other');
        $this->actingAs($f['user']);
        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1));

        $this->assertSame([$v1->id, $v2->id], $this->registry()->history($f['company']->id, $f['employee']->id)->pluck('id')->all());
        $this->assertSame([], $this->registry()->history($g['company']->id, $f['employee']->id)->pluck('id')->all());
        $this->assertNull($this->registry()->activeOn($f['company']->id, $f['employee']->id, '2025-12-31'));
        $this->assertSame($v1->id, $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-02-28')?->id);
        $this->assertSame($v2->id, $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-03-01')?->id);
        $this->assertNull($this->registry()->activeOn($g['company']->id, $f['employee']->id, '2026-03-01'));
        $this->refused(fn () => $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-02-30'), 'date');
    }

    public function test_company_employee_and_episode_isolation_is_enforced(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Isolation');
        $g = $this->salaryFixture('Synthetic SAR Isolation Other');
        $this->actingAs($f['user']);

        // Another company's employee, another employee's episode, another company's head.
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $g['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null)), 'employee_id');
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null, $f['episode2'])), 'employment_episode_id');
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$g['basic'], '100']], null)), 'lines');

        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        // A void through another company's context cannot reach it.
        $this->refused(fn () => $this->registry()->void($g['company']->id, $v1->id, ['reason' => 'Synthetic', 'expected_latest_version' => 1, 'expected_latest_state' => 'current']), 'assignment_id');
        $this->assertNull($v1->refresh()->voided_at);
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $g['company']->id)->count());
    }

    public function test_input_can_never_supply_derived_or_protected_fields(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Protected');
        $valid = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);

        foreach (['company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'version' => 1, 'line_count' => 1, 'previous_assignment_id' => null,
            'source' => 'migration', 'currency' => 'BDT', 'created_by_user_id' => $f['user']->id, 'effective_to' => '2026-12-31', 'voided_at' => null] as $field => $value) {
            $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $valid + [$field => $value]), $field);
        }
        $withExtraLineKey = $valid;
        $withExtraLineKey['lines'][0]['payroll_usage'] = 'recurring_salary';
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $withExtraLineKey), 'lines.0');
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_amounts_must_be_exact_decimal_strings(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Decimals');

        foreach ([1500.5, 1500, '1500.555', '-1', '1e3', ' 100', '100.', '.50', '1234567890123', '1,000', ''] as $bad) {
            $payload = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);
            $payload['lines'][0]['monthly_amount'] = $bad;
            $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $payload), 'lines.0.monthly_amount');
        }

        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '999999999999.99'], [$f['house'], '1500.5'], [$f['canteen'], '0']], null));
        $this->assertSame(['999999999999.99', '1500.50', '0.00'], $this->amounts($v1, [$f['basic'], $f['house'], $f['canteen']]));
    }

    public function test_heads_must_be_valid_unique_in_this_company_and_include_an_earning(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Heads');
        $company = $f['company']->id;
        $employee = $f['employee']->id;

        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-01-01', [], null)), 'lines');
        $duplicate = $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['basic'], '100']], null);
        $this->refused(fn () => $this->registry()->assign($company, $employee, $duplicate), 'lines.1.pay_component_id');
        $invalid = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);
        $invalid['lines'][0]['pay_component_id'] = 'not-a-ulid';
        $this->refused(fn () => $this->registry()->assign($company, $employee, $invalid), 'lines.0.pay_component_id');
        $unknown = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);
        $unknown['lines'][0]['pay_component_id'] = strtoupper((string) Str::ulid());
        $this->refused(fn () => $this->registry()->assign($company, $employee, $unknown), 'lines');
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-01-01', [[$f['canteen'], '100']], null)), 'lines');

        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $company)->count());
        $this->assertSame(0, AuditEvent::query()->where('company_id', $company)->where('subject_kind', AuditEvent::SUBJECT_SALARY_ASSIGNMENT)->count());
    }

    public function test_bonus_and_overtime_heads_are_excluded(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Usage');

        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['bonus'], '50']], null)), 'lines');
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['overtime'], '50']], null)), 'lines');
        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_new_use_of_an_inactive_head_or_a_head_under_an_inactive_subcategory_is_refused(): void
    {
        $f = $this->salaryFixture('Synthetic SAR New Use');
        $this->structure()->deactivateHead($f['company']->id, $f['house']->id, 'Synthetic retirement');
        $this->structure()->deactivateSubcategory($f['company']->id, $f['medicalSubcategory']->id, 'Synthetic retirement');

        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '50']], null)), 'lines');
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['medical'], '50']], null)), 'lines');

        // Adding an inactive head in a revision is also new use.
        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '100'], [$f['house'], '50']], 1)), 'lines');
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    /** D-2B-1 / D-2B-3. */
    public function test_an_inactive_head_is_carried_forward_unchanged(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Carry Head');
        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '3000']], null));
        $this->structure()->deactivateHead($f['company']->id, $f['house']->id, 'Synthetic retirement');

        // '3000.00' is the same exact decimal amount as '3000'.
        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '120'], [$f['house'], '3000.00']], 1));

        $this->assertSame(['120.00', '3000.00'], $this->amounts($v2, [$f['basic'], $f['house']]));
        $audit = AuditEvent::query()->where('subject_id', $v2->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_CREATED)->sole();
        $this->assertSame([$f['house']->id], $audit->new_value['carried_forward_inactive_pay_component_ids']);
    }

    /** D-2A-1 / D-2B-1. */
    public function test_a_head_under_an_inactive_subcategory_is_carried_forward_unchanged(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Carry Subcategory');
        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['medical'], '250.25']], null));
        $this->structure()->deactivateSubcategory($f['company']->id, $f['medicalSubcategory']->id, 'Synthetic retirement');
        $this->assertTrue($f['medical']->refresh()->active);

        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '110'], [$f['medical'], '250.25']], 1));

        $this->assertSame(['110.00', '250.25'], $this->amounts($v2, [$f['basic'], $f['medical']]));
    }

    /** D-2B-3: increasing or reducing an ineligible amount is refused. */
    public function test_increased_or_reduced_ineligible_amounts_are_refused(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Changed Ineligible');
        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '3000.00']], null));
        $this->structure()->deactivateHead($f['company']->id, $f['house']->id, 'Synthetic retirement');

        foreach (['3000.01', '2999.99', '0'] as $changed) {
            $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '100'], [$f['house'], $changed]], 1)), 'lines');
        }
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertNull(EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->sole()->effective_to);
    }

    /** D-2B-3: removing is allowed; reintroducing a removed ineligible line is refused. */
    public function test_a_removed_ineligible_head_cannot_be_reintroduced(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Reintroduce');
        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '3000']], null));
        $this->structure()->deactivateHead($f['company']->id, $f['house']->id, 'Synthetic retirement');

        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '100']], 1));
        $this->assertSame(1, $v2->line_count);
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '100'], [$f['house'], '3000']], 2)), 'lines');
        $this->assertSame(2, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
    }

    /** D-2B-3: a new employment episode has no carry-forward entitlement. */
    public function test_a_rehire_does_not_inherit_carry_forward_and_closes_the_ended_episode(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Rehire', '2026-01-01', '2026-06-30');
        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '3000']], null));
        $this->structure()->deactivateHead($f['company']->id, $f['house']->id, 'Synthetic retirement');
        $rehire = $this->episode($f['company'], $f['employee'], '2026-08-01', null);

        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-08-01', [[$f['basic'], '100'], [$f['house'], '3000']], 1, $rehire)), 'lines');
        $v2 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-08-01', [[$f['basic'], '100']], 1, $rehire));

        $this->assertSame([2, null, $rehire->id], [$v2->version, $v2->previous_assignment_id, $v2->employment_episode_id]);
        $this->assertSame('2026-08-01', $v1->refresh()->effective_to?->toDateString());
        $superseded = AuditEvent::query()->where('subject_id', $v1->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_SUPERSEDED)->sole();
        $this->assertTrue($superseded->new_value['employment_episode_changed']);

        // D-2B-4: the previous episode ended before the rehire; the old assignment stays historically valid through the gap.
        $this->assertSame('2026-06-30', substr((string) $f['episode']->refresh()->last_working_date, 0, 10));
        $this->assertTrue(substr((string) $f['episode']->last_working_date, 0, 10) < substr((string) $rehire->joining_date, 0, 10));
        $gap = $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-07-15');
        $this->assertSame($v1->id, $gap?->id);
        $this->assertSame($f['episode']->id, $gap?->employment_episode_id);
        $this->assertSame('2026-06-30', substr((string) $gap?->employmentEpisode?->last_working_date, 0, 10));
        // Assignment validity only: the gap date is after the returned episode's last working date (payroll must check it).
        $this->assertTrue(substr((string) $gap?->employmentEpisode?->last_working_date, 0, 10) < '2026-07-15');
        $this->assertSame($v2->id, $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-08-01')?->id);
        $this->assertSame(['100.00'], $this->amounts($v2, [$f['basic']]));
        $this->assertSame(1, $v2->line_count);
    }

    public function test_a_new_episode_is_refused_while_the_earlier_episode_has_not_ended(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Unended Episode');
        $f['episode']->forceFill(['episode_status' => 'inactive'])->save();
        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $second = $this->episode($f['company'], $f['employee'], '2026-03-01', null);

        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '100']], 1, $second)), 'employment_episode_id');
        $this->assertNull($v1->refresh()->effective_to);
    }

    public function test_a_stale_or_missing_expected_latest_version_is_refused(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Stale');
        $payload = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);
        unset($payload['expected_latest_version']);
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $payload), 'expected_latest_version');
        $this->refused(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], 0)), 'expected_latest_version');
        $this->conflict(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], 1)));

        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $this->conflict(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '200']], null)));
        $this->conflict(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '200']], 2)));
        $this->conflict(fn () => $this->registry()->void($f['company']->id, $v1->id, ['reason' => 'Synthetic', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']));

        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertNull($v1->refresh()->effective_to);
        $this->assertNull($v1->voided_at);
    }

    /** D-C03B: the expected state is required, valid and consistent with the expected version; no default is applied. */
    public function test_the_expected_latest_state_must_be_present_valid_and_consistent(): void
    {
        $f = $this->salaryFixture('Synthetic SAR State Shape');
        $company = $f['company']->id;
        $employee = $f['employee']->id;
        $initial = $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null);

        $missing = $initial;
        unset($missing['expected_latest_state']);
        $this->refused(fn () => $this->registry()->assign($company, $employee, $missing), 'expected_latest_state');
        foreach (['CURRENT', ' current', '', 'superseded', 1, true, []] as $malformed) {
            $this->refused(fn () => $this->registry()->assign($company, $employee, ['expected_latest_state' => $malformed] + $initial), 'expected_latest_state');
        }
        // Inconsistent combinations: a state without a version, and a version without a state.
        $this->refused(fn () => $this->registry()->assign($company, $employee, ['expected_latest_state' => 'current'] + $initial), 'expected_latest_state');
        $this->refused(fn () => $this->registry()->assign($company, $employee, ['expected_latest_state' => null] + $this->payload($f, '2026-01-01', [[$f['basic'], '100']], 1)), 'expected_latest_state');

        $this->assertSame(0, EmployeeSalaryAssignment::query()->where('company_id', $company)->count());
        // Explicit null and null is the initial assignment.
        $this->assertSame(1, $this->registry()->assign($company, $employee, $initial)->version);
    }

    /** D-C03B: version and state are both compared with the latest version under the employee lock. */
    public function test_the_expected_latest_state_guards_revision_void_replacement_and_reactivation(): void
    {
        $f = $this->salaryFixture('Synthetic SAR State Guard', '2026-01-01', '2026-06-30');
        $company = $f['company']->id;
        $employee = $f['employee']->id;

        $v1 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        // Matching version and state: ordinary revision.
        $v2 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1, null, 'current'));
        $this->assertSame([2, $v1->id], [$v2->version, $v2->previous_assignment_id]);
        // A stale version still conflicts; so does a non-matching state for the right version.
        $this->conflict(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-01', [[$f['basic'], '300']], 1, null, 'current')));
        $this->conflict(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-01', [[$f['basic'], '300']], 2, null, 'voided')));
        $this->conflict(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-01', [[$f['basic'], '300']], 2, null, 'closed')));

        $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);
        $snapshot = $this->snapshot($company);
        $audits = AuditEvent::query()->where('company_id', $company)->count();

        // The C03B case: same version number, but the latest was voided after the client loaded it.
        $this->conflict(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-01', [[$f['basic'], '300']], 2, null, 'current')));
        $this->conflict(fn () => $this->registry()->void($company, $v1->id, ['reason' => 'Synthetic', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']));
        $this->conflict(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v1, '2026-03-01', [[$f['basic'], '100']], 2, 'current')));
        // A stale-state refusal writes nothing: no salary rows, no closure, no audit event.
        $this->assertSame($snapshot, $this->snapshot($company));
        $this->assertSame($audits, AuditEvent::query()->where('company_id', $company)->count());

        // Explicit reactivation with the refreshed state.
        $v3 = $this->registry()->reactivate($company, $employee, $this->restore($v1, '2026-03-01', [[$f['basic'], '100']], 2, 'voided'));
        $this->assertSame([3, $v1->id], [$v3->version, $v3->previous_assignment_id]);
        $this->registry()->void($company, $v3->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 3, 'expected_latest_state' => 'current']);

        // Deliberate replacement after the void with the refreshed state: a new version with no predecessor.
        $v4 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-01', [[$f['basic'], '400']], 3, null, 'voided'));
        $this->assertSame([4, null], [$v4->version, $v4->previous_assignment_id]);
        $this->assertSame([null, false], [$v1->refresh()->voided_at, $v2->refresh()->voided_at === null]);

        // Rehire on a new episode still closes the earlier episode's version and needs the same preconditions.
        $rehire = $this->episode($f['company'], $f['employee'], '2026-08-01', null);
        $this->conflict(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-08-01', [[$f['basic'], '500']], 4, $rehire, 'voided')));
        $v5 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-08-01', [[$f['basic'], '500']], 4, $rehire, 'current'));
        $this->assertSame([5, null, $rehire->id], [$v5->version, $v5->previous_assignment_id, $v5->employment_episode_id]);
        $this->assertSame('2026-08-01', $v4->refresh()->effective_to?->toDateString());
    }

    public function test_effective_dates_and_overlap_are_protected(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Dates', '2026-01-01', '2026-12-31');
        $company = $f['company']->id;
        $employee = $f['employee']->id;

        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-02-30', [[$f['basic'], '100']], null)), 'effective_from_inclusive');
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '01/02/2026', [[$f['basic'], '100']], null)), 'effective_from_inclusive');
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2025-12-31', [[$f['basic'], '100']], null)), 'effective_from_inclusive');
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2027-01-01', [[$f['basic'], '100']], null)), 'effective_from_inclusive');

        $v1 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-03-01', [[$f['basic'], '100']], null));
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1)), 'effective_from_inclusive');
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-02-01', [[$f['basic'], '200']], 1)), 'effective_from_inclusive');

        $v2 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-05-01', [[$f['basic'], '200']], 1));
        $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);
        // After the void, v1 stays closed at 2026-05-01; a replacement cannot overlap it.
        $this->refused(fn () => $this->registry()->assign($company, $employee, $this->payload($f, '2026-04-30', [[$f['basic'], '200']], 2, null, 'voided')), 'effective_from_inclusive');
        $v3 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-05-01', [[$f['basic'], '250']], 2, null, 'voided'));
        $this->assertSame([3, null], [$v3->version, $v3->previous_assignment_id]);
        $this->assertSame('2026-05-01', $v1->refresh()->effective_to?->toDateString());
    }

    public function test_a_failure_after_closing_rolls_back_the_closure_the_new_version_and_its_audit(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Rollback');
        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $auditsBefore = AuditEvent::query()->where('company_id', $f['company']->id)->count();
        $linesBefore = EmployeeSalaryAssignmentLine::query()->where('company_id', $f['company']->id)->count();
        // The audit write runs after the predecessor is closed and the new version and lines are inserted.
        $this->app->instance(EmployeeAuditTrail::class, new class extends EmployeeAuditTrail
        {
            public function record(string $companyId, string $subjectKind, string $subjectId, string $actionKind, ?array $previous, ?array $new, ?string $reason = null): AuditEvent
            {
                throw new RuntimeException('Synthetic audit failure.');
            }
        });

        try {
            DB::transaction(fn () => $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '200']], 1)));
            $this->fail('The synthetic failure did not happen.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit failure.', $exception->getMessage());
        }
        $this->app->forgetInstance(EmployeeAuditTrail::class);

        $this->assertNull($v1->refresh()->effective_to);
        $this->assertNull($v1->closed_at);
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame($linesBefore, EmployeeSalaryAssignmentLine::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame($auditsBefore, AuditEvent::query()->where('company_id', $f['company']->id)->count());
    }

    public function test_void_needs_a_reason_targets_only_the_latest_and_never_reopens_the_predecessor(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Void');
        $company = $f['company']->id;
        $v1 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $v2 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '200']], 1));

        $this->refused(fn () => $this->registry()->void($company, $v1->id, ['reason' => 'Synthetic', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']), 'assignment_id');
        $this->refused(fn () => $this->registry()->void($company, $v2->id, ['reason' => '  ', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']), 'reason');
        $this->refused(fn () => $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic', 'expected_latest_version' => 2, 'expected_latest_state' => 'current', 'voided_by_user_id' => $f['user']->id]), 'voided_by_user_id');

        $voided = $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);

        $this->assertNotNull($voided->voided_at);
        $this->assertSame([$f['user']->id, 'Synthetic entry error'], [$voided->voided_by_user_id, $voided->void_reason]);
        $this->assertSame('2026-03-01', $v1->refresh()->effective_to?->toDateString());
        $this->assertNull($v1->voided_at);
        $this->assertNull($this->registry()->activeOn($company, $f['employee']->id, '2026-03-15'));
        $this->refused(fn () => $this->registry()->void($company, $v2->id, ['reason' => 'Again', 'expected_latest_version' => 2, 'expected_latest_state' => 'voided']), 'assignment_id');
        $audit = AuditEvent::query()->where('subject_id', $v2->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_VOIDED)->sole();
        $this->assertSame(['Synthetic entry error', true, 2], [$audit->reason, $audit->new_value['voided'], $audit->new_value['version']]);
    }

    /** D-2B-2: an ordinary replacement after a void has no carry-forward base. */
    public function test_an_ordinary_replacement_after_a_void_needs_currently_eligible_heads(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Replace After Void');
        $company = $f['company']->id;
        $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100'], [$f['house'], '3000']], null));
        $this->structure()->deactivateHead($company, $f['house']->id, 'Synthetic retirement');
        $v2 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '120'], [$f['house'], '3000']], 1));
        $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);

        $this->refused(fn () => $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '120'], [$f['house'], '3000']], 2, null, 'voided')), 'lines');
        $v3 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '120']], 2, null, 'voided'));
        $this->assertSame([3, null], [$v3->version, $v3->previous_assignment_id]);
    }

    /** D-2B-2: exact, explicit reactivation of the immediately preceding non-voided version. */
    public function test_exact_reactivation_after_a_void_restores_the_preceding_version_without_changing_history(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Reactivate');
        $company = $f['company']->id;
        $v1 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100.10'], [$f['house'], '3000'], [$f['medical'], '250.25']], null));
        // Two ineligible heads: HOUSE_RENT is inactive itself; MEDICAL stays active under a separate subcategory that is deactivated.
        $this->structure()->deactivateHead($company, $f['house']->id, 'Synthetic retirement');
        $v2 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-03-01', [[$f['basic'], '150'], [$f['house'], '3000'], [$f['medical'], '250.25']], 1));
        $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);
        $this->structure()->deactivateSubcategory($company, $f['medicalSubcategory']->id, 'Synthetic retirement');
        $this->assertFalse($f['house']->refresh()->active);
        $this->assertTrue($f['medical']->refresh()->active);
        $this->assertFalse($f['medicalSubcategory']->refresh()->active);
        $before = $this->snapshot($company);

        $v3 = $this->registry()->reactivate($company, $f['employee']->id, $this->restore($v1, '2026-03-01', [[$f['basic'], '100.1'], [$f['house'], '3000.00'], [$f['medical'], '250.25']], 2));

        $this->assertSame([3, $v1->id, $f['episode']->id, '2026-03-01', null, 3], [$v3->version, $v3->previous_assignment_id, $v3->employment_episode_id, $v3->effective_from->toDateString(), $v3->effective_to, $v3->line_count]);
        $this->assertSame(['100.10', '3000.00', '250.25'], $this->amounts($v3, [$f['basic'], $f['house'], $f['medical']]));
        $this->assertSame($before, array_slice($this->snapshot($company), 0, count($before)));
        $this->assertSame($v3->id, $this->registry()->activeOn($company, $f['employee']->id, '2026-03-01')?->id);

        $audit = AuditEvent::query()->where('subject_id', $v3->id)->sole();
        $this->assertSame([AuditEvent::SUBJECT_SALARY_ASSIGNMENT, AuditEvent::ACTION_SALARY_ASSIGNMENT_REACTIVATED, $f['user']->id, 'Synthetic restoration'], [$audit->subject_kind, $audit->action_kind, $audit->acting_user_id, $audit->reason]);
        $this->assertSame([$v1->id, 1, $v2->id, 2, 3], [$audit->new_value['restored_from_assignment_id'], $audit->new_value['restored_from_version'], $audit->new_value['voided_assignment_id'], $audit->new_value['voided_version'], $audit->new_value['version']]);
        // v1 was superseded once (by v2) and is not closed or superseded again by the restoration.
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $v1->id)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_SUPERSEDED)->count());
        $this->assertAuditHasNoAmounts($f['company'], ['100.10', '100.1', '3000', '150', '250.25']);
    }

    public function test_reactivation_refuses_modified_payloads_wrong_sources_and_dates(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Reactivate Refusals');
        $g = $this->salaryFixture('Synthetic SAR Reactivate Refusals Other');
        $this->actingAs($f['user']);
        $company = $f['company']->id;
        $employee = $f['employee']->id;
        $v1 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $v2 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-02-01', [[$f['basic'], '200'], [$f['house'], '50']], 1));

        // The latest version is not voided.
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v1, '2026-02-01', [[$f['basic'], '100']], 2, 'current')), 'restore_from_assignment_id');

        $v3 = $this->registry()->assign($company, $employee, $this->payload($f, '2026-03-01', [[$f['basic'], '300']], 2));
        $this->registry()->void($company, $v3->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 3, 'expected_latest_state' => 'current']);

        // Modified payloads: changed amount, missing line, extra line.
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200.01'], [$f['house'], '50']], 3)), 'lines');
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200']], 3)), 'lines');
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50'], [$f['canteen'], '10']], 3)), 'lines');
        // An arbitrary older source.
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v1, '2026-03-01', [[$f['basic'], '100']], 3)), 'restore_from_assignment_id');
        // The voided version itself.
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v3, '2026-03-01', [[$f['basic'], '300']], 3)), 'restore_from_assignment_id');
        // A start inside the restored version's own period.
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-02-28', [[$f['basic'], '200'], [$f['house'], '50']], 3)), 'effective_from_inclusive');
        // Stale version, protected fields, missing reason.
        $this->conflict(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50']], 2)));
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50']], 3) + ['previous_assignment_id' => $v2->id]), 'previous_assignment_id');
        $this->refused(fn () => $this->registry()->reactivate($company, $employee, ['reason' => ''] + $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50']], 3)), 'reason');
        // Another company's context, and another employee.
        $this->refused(fn () => $this->registry()->reactivate($g['company']->id, $employee, $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50']], 3)), 'employee_id');
        $this->refused(fn () => $this->registry()->reactivate($company, $f['employee2']->id, $this->restore($v2, '2026-03-01', [[$f['basic'], '200'], [$f['house'], '50']], null)), 'restore_from_assignment_id');

        $this->assertSame(3, EmployeeSalaryAssignment::query()->where('company_id', $company)->count());
        $this->assertSame(0, AuditEvent::query()->where('company_id', $company)->where('action_kind', AuditEvent::ACTION_SALARY_ASSIGNMENT_REACTIVATED)->count());
    }

    public function test_cross_episode_reactivation_is_refused(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Reactivate Episode', '2026-01-01', '2026-06-30');
        $company = $f['company']->id;
        $v1 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $rehire = $this->episode($f['company'], $f['employee'], '2026-08-01', null);
        $v2 = $this->registry()->assign($company, $f['employee']->id, $this->payload($f, '2026-08-01', [[$f['basic'], '100']], 1, $rehire));
        $this->registry()->void($company, $v2->id, ['reason' => 'Synthetic entry error', 'expected_latest_version' => 2, 'expected_latest_state' => 'current']);

        $this->refused(fn () => $this->registry()->reactivate($company, $f['employee']->id, $this->restore($v1, '2026-08-01', [[$f['basic'], '100']], 2)), 'restore_from_assignment_id');
        $this->assertSame(2, EmployeeSalaryAssignment::query()->where('company_id', $company)->count());
    }

    /**
     * D-2B-6: both registries run mutations with a transaction-local 5s lock timeout and hand the enclosing
     * transaction its own value back. (The test transaction is the enclosing transaction; the registry runs in a savepoint.)
     * This checks the setting only; actual lock waits and contention are PAY-M1a-C.
     */
    public function test_mutations_apply_a_transaction_local_lock_timeout_and_restore_the_enclosing_value(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Lock Timeout');
        $probe = $this->auditProbe();
        DB::statement("set local lock_timeout = '17s'");

        $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $this->assertSame(['5s'], array_values(array_unique($probe->seen)));
        $this->assertSame('17s', $this->lockTimeout());

        $probe->seen = [];
        $this->structure()->createSubcategory($f['company']->id, ['kind' => 'earning', 'code' => 'TIMEOUT_PROBE', 'name' => 'Timeout probe']);
        $this->assertSame(['5s'], $probe->seen);
        $this->assertSame('17s', $this->lockTimeout());

        // Read-only lookups do not touch the setting.
        $this->registry()->history($f['company']->id, $f['employee']->id);
        $this->registry()->activeOn($f['company']->id, $f['employee']->id, '2026-01-01');
        $this->assertSame('17s', $this->lockTimeout());
        $this->app->forgetInstance(EmployeeAuditTrail::class);
    }

    /** D-2B-6: a lock timeout rolls back the operation, becomes a sanitized 409, is not retried and does not leak. */
    public function test_a_lock_timeout_rolls_back_restores_the_enclosing_value_and_is_not_retried(): void
    {
        $f = $this->salaryFixture('Synthetic SAR Lock Timeout Failure');
        $v1 = $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-01-01', [[$f['basic'], '100']], null));
        $auditsBefore = AuditEvent::query()->where('company_id', $f['company']->id)->count();
        DB::statement("set local lock_timeout = '17s'");
        // The failure is raised after the predecessor was closed and the new version inserted.
        $probe = $this->auditProbe($this->queryError('55P03', 'ERROR:  canceling statement due to lock timeout Failing row contains (12345.67)'));

        try {
            $this->registry()->assign($f['company']->id, $f['employee']->id, $this->payload($f, '2026-02-01', [[$f['basic'], '200']], 1));
            $this->fail('The synthetic lock timeout did not happen.');
        } catch (ConflictHttpException $conflict) {
            $this->assertSafe($conflict);
            $this->assertStringNotContainsString('lock timeout', $conflict->getMessage());
        }
        $this->app->forgetInstance(EmployeeAuditTrail::class);

        $this->assertSame(1, $probe->calls, 'The operation was retried.');
        $this->assertSame(['5s'], $probe->seen);
        $this->assertSame('17s', $this->lockTimeout());
        $this->assertNull($v1->refresh()->effective_to);
        $this->assertSame(1, EmployeeSalaryAssignment::query()->where('company_id', $f['company']->id)->count());
        $this->assertSame($auditsBefore, AuditEvent::query()->where('company_id', $f['company']->id)->count());
    }

    /** D-2B-6: lock timeouts, and deadlocks Laravel rewraps inside an enclosing transaction, become a sanitized 409. */
    public function test_lock_timeout_and_nested_deadlock_failures_translate_to_a_sanitized_conflict(): void
    {
        $errors = new SalaryDatabaseErrors;
        $sensitive = 'Failing row contains (12345.67)';

        $timeout = $errors->translate($this->queryError('55P03', 'ERROR:  canceling statement due to lock timeout '.$sensitive));
        $this->assertInstanceOf(ConflictHttpException::class, $timeout);
        $this->assertSafe($timeout);

        foreach (['40P01' => 'ERROR:  deadlock detected ', '40001' => 'ERROR:  could not serialize access due to concurrent update '] as $state => $message) {
            $original = $this->queryError($state, $message.$sensitive);
            $wrapped = new DeadlockException($original->getMessage(), 0, $original);
            $translated = $errors->translate($wrapped);
            $this->assertInstanceOf(ConflictHttpException::class, $translated, $state);
            $this->assertSafe($translated);
        }
    }

    public function test_assignment_database_failures_are_translated_without_sensitive_text(): void
    {
        $errors = new SalaryDatabaseErrors;
        $sensitive = 'Failing row contains (12345.67)';

        $overlap = $errors->translate($this->queryError('23P01', 'ERROR:  conflicting key value violates exclusion constraint "employee_salary_assignments_no_overlap"'."\nDETAIL:  ".$sensitive));
        $this->assertInstanceOf(ValidationException::class, $overlap);
        $this->assertArrayHasKey('effective_from_inclusive', $overlap->errors());
        $this->assertSafe($overlap);

        $usage = $errors->translate($this->queryError('23503', 'ERROR:  insert or update on table violates foreign key constraint "employee_salary_assignment_lines_component_usage_fkey"'."\nDETAIL:  ".$sensitive));
        $this->assertArrayHasKey('lines', $usage instanceof ValidationException ? $usage->errors() : []);
        $this->assertSafe($usage);

        $version = $errors->translate($this->queryError('23505', 'ERROR:  duplicate key value violates unique constraint "employee_salary_assignments_version_unique"'."\nDETAIL:  ".$sensitive));
        $this->assertInstanceOf(ConflictHttpException::class, $version);
        $this->assertSafe($version);

        $overflow = $errors->translate($this->queryError('22003', 'ERROR:  numeric field overflow '.$sensitive));
        $this->assertArrayHasKey('request', $overflow instanceof ValidationException ? $overflow->errors() : []);
        $this->assertSafe($overflow);

        $refusal = $errors->translate($this->queryError('P0001', 'ERROR:  A salary assignment cannot start on or before an existing version. '.$sensitive), 'Synthetic safe refusal.');
        $this->assertSame(['request' => ['Synthetic safe refusal.']], $refusal instanceof ValidationException ? $refusal->errors() : []);
        $this->assertSafe($refusal);
    }

    /**
     * @return array<string, mixed>
     */
    private function salaryFixture(string $name, string $joining = '2026-01-01', ?string $lastWorking = null): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        $this->actingAs($user);
        $employee = $this->employee($company, strtoupper(Str::random(8)));
        $employee2 = $this->employee($company, strtoupper(Str::random(8)));
        $fixed = $this->paySubcategory($company, $user, 'FIXED_SALARY', PayComponent::KIND_EARNING);
        $allowances = $this->paySubcategory($company, $user, 'ALLOWANCE', PayComponent::KIND_EARNING);
        $medicalSubcategory = $this->paySubcategory($company, $user, 'MEDICAL', PayComponent::KIND_EARNING);
        $variable = $this->paySubcategory($company, $user, 'VARIABLE', PayComponent::KIND_EARNING);
        $deductions = $this->paySubcategory($company, $user, 'DEDUCTION', PayComponent::KIND_DEDUCTION);

        return [
            'company' => $company,
            'user' => $user,
            'employee' => $employee,
            'episode' => $this->episode($company, $employee, $joining, $lastWorking),
            'employee2' => $employee2,
            'episode2' => $this->episode($company, $employee2, $joining, null),
            'medicalSubcategory' => $medicalSubcategory,
            'basic' => $this->payComponent($company, $user, $fixed, 'BASIC', 'fixed_pay', PayComponent::CALCULATION_PRORATED),
            'house' => $this->payComponent($company, $user, $allowances, 'HOUSE_RENT', 'allowance', PayComponent::CALCULATION_PRORATED),
            'medical' => $this->payComponent($company, $user, $medicalSubcategory, 'MEDICAL', 'allowance', PayComponent::CALCULATION_FIXED_MONTHLY),
            'bonus' => $this->payComponent($company, $user, $variable, 'FESTIVAL_BONUS', 'bonus', PayComponent::CALCULATION_FIXED_MONTHLY),
            'overtime' => $this->payComponent($company, $user, $variable, 'FLAT_OT', 'overtime', PayComponent::CALCULATION_FIXED_MONTHLY),
            'canteen' => $this->payComponent($company, $user, $deductions, 'CANTEEN', 'fixed_deduction', PayComponent::CALCULATION_FIXED_MONTHLY),
        ];
    }

    private function paySubcategory(Company $company, User $user, string $code, string $kind): PaySubcategory
    {
        return PaySubcategory::query()->create([
            'company_id' => $company->id,
            'kind' => $kind,
            'code' => $code,
            'name' => 'Synthetic '.$code,
            'display_order' => 0,
            'created_by_user_id' => $user->id,
        ]);
    }

    private function episode(Company $company, Employee $employee, string $joining, ?string $lastWorking): EmploymentEpisode
    {
        return EmploymentEpisode::query()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'joining_date' => $joining,
            'last_working_date' => $lastWorking,
            'episode_status' => $lastWorking === null ? 'Open' : 'separated',
        ]);
    }

    private function payComponent(Company $company, User $user, PaySubcategory $subcategory, string $code, string $purpose, string $calculation): PayComponent
    {
        [$kind, $usage] = PayComponent::PURPOSES[$purpose];

        return PayComponent::query()->create([
            'company_id' => $company->id,
            'subcategory_id' => $subcategory->id,
            'code' => $code,
            'name' => 'Synthetic '.$code,
            'kind' => $kind,
            'purpose' => $purpose,
            'payroll_usage' => $usage,
            'calculation' => $calculation,
            'display_order' => 0,
            'created_by_user_id' => $user->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  list<array{0: PayComponent, 1: mixed}>  $lines
     * @return array<string, mixed>
     */
    private function payload(array $f, string $from, array $lines, ?int $expected, ?EmploymentEpisode $episode = null, ?string $state = null): array
    {
        return [
            'employment_episode_id' => ($episode ?? $f['episode'])->id,
            'effective_from_inclusive' => $from,
            'reason' => 'Synthetic salary change',
            'expected_latest_version' => $expected,
            // D-C03B: the usual expectation is null with no version, otherwise current; other states are passed explicitly.
            'expected_latest_state' => $state ?? ($expected === null ? null : 'current'),
            'lines' => array_map(fn (array $line): array => ['pay_component_id' => $line[0]->id, 'monthly_amount' => $line[1]], $lines),
        ];
    }

    /**
     * @param  list<array{0: PayComponent, 1: string}>  $lines
     * @return array<string, mixed>
     */
    private function restore(EmployeeSalaryAssignment $source, string $from, array $lines, ?int $expected, ?string $state = null): array
    {
        return [
            'restore_from_assignment_id' => $source->id,
            'effective_from_inclusive' => $from,
            'reason' => 'Synthetic restoration',
            'expected_latest_version' => $expected,
            // D-C03B: a restoration normally expects a voided latest version.
            'expected_latest_state' => $state ?? ($expected === null ? null : 'voided'),
            'lines' => array_map(fn (array $line): array => ['pay_component_id' => $line[0]->id, 'monthly_amount' => $line[1]], $lines),
        ];
    }

    /**
     * @param  list<PayComponent>  $heads
     * @return list<string>
     */
    private function amounts(EmployeeSalaryAssignment $assignment, array $heads): array
    {
        $lines = $assignment->lines()->get()->keyBy('pay_component_id');

        return array_map(fn (PayComponent $head): string => (string) $lines->get($head->id)?->monthly_amount, $heads);
    }

    /**
     * Every assignment row and line of the company, oldest version first.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshot(string $companyId): array
    {
        return EmployeeSalaryAssignment::query()
            ->where('company_id', $companyId)
            ->orderBy('version')
            ->with(['lines' => fn ($query) => $query->orderBy('pay_component_id')])
            ->get()
            ->map(fn (EmployeeSalaryAssignment $assignment): array => $assignment->getRawOriginal() + ['lines' => $assignment->lines->map->getRawOriginal()->all()])
            ->all();
    }

    /**
     * @param  list<string>  $amounts
     */
    private function assertAuditHasNoAmounts(Company $company, array $amounts): void
    {
        $events = AuditEvent::query()->where('company_id', $company->id)->where('subject_kind', AuditEvent::SUBJECT_SALARY_ASSIGNMENT)->get();
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $text = json_encode([$event->previous_value, $event->new_value]);
            foreach ($amounts as $amount) {
                $this->assertStringNotContainsString('"'.$amount.'"', (string) $text);
                $this->assertStringNotContainsString(':'.$amount, (string) $text);
            }
            $this->assertStringNotContainsString('monthly_amount', (string) $text);
        }
    }

    private function lockTimeout(): string
    {
        return (string) DB::selectOne("select current_setting('lock_timeout') as value")->value;
    }

    /**
     * Replaces the audit trail for this test: records lock_timeout as seen inside the registry transaction and counts calls.
     * With $failure it throws instead of writing, after all earlier writes of the operation.
     */
    private function auditProbe(?\Throwable $failure = null): EmployeeAuditTrail
    {
        $probe = new class($failure) extends EmployeeAuditTrail
        {
            /** @var list<string> */
            public array $seen = [];

            public int $calls = 0;

            public function __construct(private ?\Throwable $failure) {}

            public function record(string $companyId, string $subjectKind, string $subjectId, string $actionKind, ?array $previous, ?array $new, ?string $reason = null): AuditEvent
            {
                $this->calls++;
                $this->seen[] = (string) DB::selectOne("select current_setting('lock_timeout') as value")->value;
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return parent::record($companyId, $subjectKind, $subjectId, $actionKind, $previous, $new, $reason);
            }
        };
        $this->app->instance(EmployeeAuditTrail::class, $probe);

        return $probe;
    }

    private function registry(): SalaryAssignmentRegistry
    {
        return app(SalaryAssignmentRegistry::class);
    }

    private function structure(): SalaryStructureRegistry
    {
        return app(SalaryStructureRegistry::class);
    }

    private function refused(callable $work, string $field): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail('The registry accepted a refused change for '.$field.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function conflict(callable $work): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail('The registry accepted a stale change.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('Reload and try again.', $exception->getMessage());
        }
    }

    private function queryError(string $state, string $driverMessage): QueryException
    {
        $pdo = new PDOException('SQLSTATE['.$state.']: '.$driverMessage);
        $pdo->errorInfo = [$state, 7, $driverMessage];

        return new QueryException('pgsql', 'insert into "employee_salary_assignment_lines" ("monthly_amount") values (?)', ['12345.67'], $pdo);
    }

    private function assertSafe(\Throwable $translated): void
    {
        $text = $translated->getMessage().' '.json_encode($translated instanceof ValidationException ? $translated->errors() : []);
        $this->assertStringNotContainsString('12345.67', $text);
        $this->assertStringNotContainsString('DETAIL', $text);
        $this->assertStringNotContainsString('Failing row', $text);
        $this->assertStringNotContainsString('insert into', $text);
        $this->assertStringNotContainsString('constraint', $text);
        $this->assertNull($translated->getPrevious());
    }
}
