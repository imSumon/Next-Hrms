<?php

namespace Tests\Feature;

use App\Models\AttendancePayrollActionGrant;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryAssignment;
use App\Models\EmployeeSalaryAssignmentLine;
use App\Models\EmploymentEpisode;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M1a schema tests for the payroll salary-structure foundation
 * (docs/UNIVERSAL_HRMS_PAYROLL_PHASE1_DECISION.md sections 14-17, Option D).
 *
 * NOT VERIFIED: written at Gate PAY-M1a and not run. They need migration
 * 2026_11_19_090000 applied to proedge_new_hrms_test, which belongs to the
 * separately authorized Gate PAY-M1a-T. Synthetic companies only; every test
 * runs inside a rolled-back transaction. Deferred checks are forced with
 * SET CONSTRAINTS ... IMMEDIATE, and expected failures run inside a savepoint.
 *
 * True two-session concurrency and cross-transaction late insertion are proven
 * only in the separately authorized isolated-database gate (section 17.1); here
 * late insertion is shown through the declared count, which applies in every
 * transaction.
 */
class PayrollSalaryStructureSchemaTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    /** ATT-FIX-01B2: these tests record their own employment episodes. */
    protected function syntheticEmploymentEpisodes(): bool
    {
        return false;
    }

    private const CHECK = EmployeeSalaryAssignment::DEFERRED_LINE_CHECK;

    public function test_the_schema_constraints_and_triggers_are_present(): void
    {
        $tables = "'pay_components'::regclass, 'employee_salary_assignments'::regclass, 'employee_salary_assignment_lines'::regclass";
        $constraints = collect(DB::select("select conname, contype, pg_get_constraintdef(oid) as def from pg_constraint where conrelid in ($tables)"))->keyBy('conname');

        $this->assertSame('x', $constraints['employee_salary_assignments_no_overlap']->contype);
        $this->assertStringContainsString('voided_at IS NULL', $constraints['employee_salary_assignments_no_overlap']->def);
        foreach ([
            'pay_components_code_chk', 'pay_components_name_chk', 'pay_components_kind_chk', 'pay_components_calculation_chk',
            'pay_components_deduction_fixed_chk', 'pay_components_display_order_chk', 'pay_components_deactivation_chk',
            'employee_salary_assignments_version_chk', 'employee_salary_assignments_line_count_chk', 'employee_salary_assignments_interval_chk',
            'employee_salary_assignments_currency_chk', 'employee_salary_assignments_source_chk', 'employee_salary_assignments_reason_chk',
            'employee_salary_assignments_previous_chk', 'employee_salary_assignments_closed_chk', 'employee_salary_assignments_voided_chk',
            'employee_salary_assignment_lines_amount_chk',
        ] as $check) {
            $this->assertSame('c', $constraints[$check]->contype, $check);
        }
        $this->assertStringContainsString('line_count >= 1', $constraints['employee_salary_assignments_line_count_chk']->def);
        foreach ([
            'pay_components_company_fkey', 'employee_salary_assignments_employee_fkey', 'employee_salary_assignments_episode_fkey',
            'employee_salary_assignments_previous_fkey', 'employee_salary_assignment_lines_assignment_fkey', 'employee_salary_assignment_lines_component_fkey',
        ] as $foreignKey) {
            $this->assertSame('f', $constraints[$foreignKey]->contype, $foreignKey);
        }
        foreach (['pay_components_company_code_unique', 'employee_salary_assignments_version_unique', 'employee_salary_assignment_lines_component_unique'] as $unique) {
            $this->assertSame('u', $constraints[$unique]->contype, $unique);
        }

        $triggers = collect(DB::select("select tgname, tgenabled, tgdeferrable, tginitdeferred from pg_trigger where not tgisinternal and tgrelid in ($tables)"))->keyBy('tgname');
        foreach ([
            'pay_components_guard_row', 'pay_components_guard_truncate',
            'employee_salary_assignments_guard_row', 'employee_salary_assignments_guard_truncate',
            'employee_salary_assignment_lines_guard_row', 'employee_salary_assignment_lines_guard_truncate',
            self::CHECK,
        ] as $trigger) {
            $this->assertSame('O', $triggers[$trigger]->tgenabled, $trigger);
        }
        $this->assertTrue((bool) $triggers[self::CHECK]->tgdeferrable);
        $this->assertTrue((bool) $triggers[self::CHECK]->tginitdeferred);

        $amount = DB::selectOne("select numeric_precision, numeric_scale from information_schema.columns where table_name = 'employee_salary_assignment_lines' and column_name = 'monthly_amount'");
        $this->assertSame([14, 2], [(int) $amount->numeric_precision, (int) $amount->numeric_scale]);
        $comment = DB::selectOne("select col_description('employee_salary_assignments'::regclass, attnum) as text from pg_attribute where attrelid = 'employee_salary_assignments'::regclass and attname = 'effective_to'")->text;
        $this->assertStringContainsString('EXCLUSIVE', (string) $comment);
        $this->assertTrue(DB::table('pg_extension')->where('extname', 'btree_gist')->exists());
    }

    public function test_pay_components_are_validated_unique_per_company_and_frozen(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Components');
        $insert = fn (array $overrides) => DB::table('pay_components')->insert($overrides + [
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'code' => 'OTHER', 'name' => 'Other',
            'kind' => 'earning', 'calculation' => 'fixed_monthly', 'created_by_user_id' => $f['user']->id,
            'subcategory_id' => $f['allowances']->id, 'purpose' => 'other_earning', 'payroll_usage' => 'recurring_salary',
        ]);

        $this->assertRefused(fn () => $insert(['code' => 'bad code']), '23514');
        $this->assertRefused(fn () => $insert(['kind' => 'bonus']), '23514');
        $this->assertRefused(fn () => $insert(['calculation' => 'formula']), '23514');
        $this->assertRefused(fn () => $insert(['kind' => 'deduction', 'calculation' => 'prorated_by_payable_days']), '23514');
        $this->assertRefused(fn () => $insert(['name' => ' ']), '23514');
        $this->assertRefused(fn () => $insert(['code' => 'BASIC']), '23505');
        $this->assertRefused(fn () => $insert(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $f['user']->id]), 'P0001');

        $other = $this->salaryFixture('Synthetic PAY Components Other');
        $this->assertSame('BASIC', $other['basic']->code);

        $basic = fn () => DB::table('pay_components')->where('id', $f['basic']->id);
        $this->assertRefused(fn () => $basic()->update(['kind' => 'deduction', 'calculation' => 'fixed_monthly']), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['code' => 'BASIC_PAY']), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['calculation' => 'fixed_monthly']), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['company_id' => $other['company']->id]), 'P0001');

        $basic()->update(['name' => 'Basic salary', 'display_order' => 1]);
        $this->assertSame('Basic salary', $basic()->value('name'));
        $basic()->update(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $f['user']->id]);
        $this->assertRefused(fn () => $basic()->update(['active' => true, 'deactivated_at' => null, 'deactivated_by_user_id' => null]), 'P0001');
        $this->assertRefused(fn () => $basic()->delete(), 'P0001');
        $this->assertRefused(fn () => DB::statement('TRUNCATE pay_components CASCADE'), 'P0001');
    }

    public function test_a_complete_assignment_passes_the_deferred_check_and_keeps_exact_amounts(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Complete');
        $assignment = $this->assign($f, '2026-02-01', [[$f['basic'], '12345.67'], [$f['house'], '0.00'], [$f['canteen'], '150.50']]);

        $this->forceLineCheck();

        $amounts = EmployeeSalaryAssignmentLine::query()->where('salary_assignment_id', $assignment->id)->orderBy('monthly_amount')->pluck('monthly_amount')->all();
        $this->assertSame(['0.00', '150.50', '12345.67'], $amounts);
        $this->assertSame(3, $assignment->fresh()->line_count);
        $this->assertSame(1, $assignment->fresh()->version);
    }

    public function test_amounts_must_be_non_negative_and_fit_the_precision(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Amounts');

        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '-1.00']]), '23514');
        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '1000000000000.00']]), '22003');
    }

    public function test_an_assignment_with_zero_lines_cannot_commit(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Zero Lines');

        $this->assertRefused(function () use ($f): void {
            $this->assign($f, '2026-02-01', [], 1);
            DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE');
        }, '23514');
        $this->deferLineCheck();

        $this->assertSame(0, DB::table('employee_salary_assignments')->where('company_id', $f['company']->id)->count());
    }

    public function test_fewer_lines_than_declared_cannot_commit(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Missing Lines');

        $this->assertRefused(function () use ($f): void {
            $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$f['house'], '50.00']], 3);
            DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE');
        }, '23514');
        $this->deferLineCheck();
    }

    public function test_an_assignment_without_an_earning_line_cannot_commit(): void
    {
        $f = $this->salaryFixture('Synthetic PAY No Earning');

        $this->assertRefused(function () use ($f): void {
            $this->assign($f, '2026-02-01', [[$f['canteen'], '100.00']]);
            DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE');
        }, '23514');
        $this->deferLineCheck();
    }

    public function test_a_line_beyond_the_declared_count_is_refused_even_by_direct_sql(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Extra Line');
        $assignment = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);

        // Before the deferred check runs: the declared count is already reached.
        $this->assertRefused(fn () => $this->line($assignment, $f['house'], '10.00'), 'P0001');

        $this->forceLineCheck();

        // After the check (a later insertion): still refused, through the model and through direct SQL.
        $this->assertRefused(fn () => $this->line($assignment, $f['canteen'], '10.00'), 'P0001');
        $this->assertRefused(fn () => DB::table('employee_salary_assignment_lines')->insert([
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'salary_assignment_id' => $assignment->id,
            'pay_component_id' => $f['canteen']->id, 'monthly_amount' => '10.00',
        ]), 'P0001');
        $this->assertSame(1, DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $assignment->id)->count());
    }

    public function test_lines_and_the_declared_count_are_immutable_and_history_cannot_be_deleted(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Immutable');
        $assignment = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$f['canteen'], '20.00']]);
        $this->forceLineCheck();
        $lines = fn () => DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $assignment->id);
        $row = fn () => DB::table('employee_salary_assignments')->where('id', $assignment->id);

        $this->assertRefused(fn () => $lines()->update(['monthly_amount' => '999.00']), 'P0001');
        $this->assertRefused(fn () => $lines()->delete(), 'P0001');
        $this->assertRefused(fn () => DB::statement('TRUNCATE employee_salary_assignment_lines'), 'P0001');
        $this->assertRefused(fn () => $row()->update(['line_count' => 3]), 'P0001');
        $this->assertRefused(fn () => $row()->update(['reason' => 'Edited']), 'P0001');
        $this->assertRefused(fn () => $row()->delete(), 'P0001');
        $this->assertRefused(fn () => DB::statement('TRUNCATE employee_salary_assignments CASCADE'), 'P0001');
        $this->assertSame(['100.00', '20.00'], $lines()->orderByDesc('monthly_amount')->pluck('monthly_amount')->map(fn ($amount) => (string) $amount)->all());
    }

    public function test_created_at_is_set_by_the_database_not_the_client(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Created At');
        $id = strtoupper((string) Str::ulid());
        DB::table('employee_salary_assignments')->insert([
            'id' => $id, 'company_id' => $f['company']->id, 'employee_id' => $f['employee']->id, 'employment_episode_id' => $f['episode']->id,
            'version' => 1, 'effective_from' => '2026-02-01', 'currency' => 'BDT', 'source' => 'manual', 'reason' => 'Synthetic salary',
            'line_count' => 1, 'created_by_user_id' => $f['user']->id, 'created_at' => '2000-01-01 00:00:00+00',
        ]);
        DB::table('employee_salary_assignment_lines')->insert([
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'salary_assignment_id' => $id,
            'pay_component_id' => $f['basic']->id, 'monthly_amount' => '100.00', 'created_at' => '2000-01-01 00:00:00+00',
        ]);
        $this->forceLineCheck();

        $this->assertNotSame('2000', substr((string) DB::table('employee_salary_assignments')->where('id', $id)->value('created_at'), 0, 4));
        $this->assertNotSame('2000', substr((string) DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $id)->value('created_at'), 0, 4));
    }

    public function test_overlapping_non_voided_versions_are_refused(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Overlap');
        $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);
        $this->forceLineCheck();

        // The open version 1 was not closed, so version 2 would overlap it.
        $this->assertRefused(fn () => $this->assign($f, '2026-03-01', [[$f['basic'], '120.00']]), '23P01');
        $this->assertRefused(fn () => DB::table('employee_salary_assignments')->insert([
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'employee_id' => $f['employee']->id,
            'employment_episode_id' => $f['episode']->id, 'version' => 2, 'effective_from' => '2026-04-01', 'currency' => 'BDT',
            'source' => 'manual', 'reason' => 'Direct overlap', 'line_count' => 1, 'created_by_user_id' => $f['user']->id,
        ]), '23P01');
    }

    public function test_a_replacement_closes_the_previous_version_on_a_half_open_boundary(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Boundary');
        $first = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);
        $this->close($first, '2026-03-01', $f['user']);
        $second = $this->assign($f, '2026-03-01', [[$f['basic'], '120.00']], null, $first->id);
        $this->forceLineCheck();

        $this->assertSame($first->id, $this->activeOn($f, '2026-02-28'));
        $this->assertSame($second->id, $this->activeOn($f, '2026-03-01'));
        $this->assertSame('2026-02-28', $first->fresh()->effectiveUntilInclusive()?->toDateString());
        $this->assertNull($second->fresh()->effectiveUntilInclusive());
        $this->assertSame(2, $second->fresh()->version);
    }

    public function test_closing_is_one_way_and_a_closed_version_cannot_reopen_or_change(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Closing');
        $first = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);
        $this->forceLineCheck();
        $row = fn () => DB::table('employee_salary_assignments')->where('id', $first->id);

        $this->assertRefused(fn () => $row()->update(['effective_to' => '2026-03-01', 'closed_at' => now()]), 'P0001');
        $this->assertRefused(fn () => $row()->update(['effective_to' => '2026-03-01', 'closed_at' => now(), 'closed_by_user_id' => $f['user']->id, 'reason' => 'Changed while closing']), 'P0001');
        $this->close($first, '2026-03-01', $f['user']);

        $this->assertRefused(fn () => $row()->update(['effective_to' => null, 'closed_at' => null, 'closed_by_user_id' => null]), 'P0001');
        $this->assertRefused(fn () => $row()->update(['effective_to' => '2026-04-01']), 'P0001');
        $this->assertSame('2026-03-01', (string) $row()->value('effective_to'));
    }

    public function test_voiding_never_reactivates_the_previous_version_and_restoring_is_explicit(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Voiding');
        $first = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$f['canteen'], '10.00']]);
        $this->close($first, '2026-03-01', $f['user']);
        $second = $this->assign($f, '2026-03-01', [[$f['basic'], '130.00']], null, $first->id);
        $this->forceLineCheck();
        $row = fn (EmployeeSalaryAssignment $assignment) => DB::table('employee_salary_assignments')->where('id', $assignment->id);

        $this->assertRefused(fn () => $this->voidAssignment($first, $f['user']), 'P0001');
        $this->assertRefused(fn () => $row($second)->update(['voided_at' => now(), 'voided_by_user_id' => $f['user']->id, 'void_reason' => ' ']), '23514');
        $this->voidAssignment($second, $f['user']);

        // The previous version stays closed: nothing is reactivated automatically.
        $this->assertSame('2026-03-01', (string) $row($first)->value('effective_to'));
        $this->assertNotNull($row($first)->value('closed_at'));
        $this->assertNull($this->activeOn($f, '2026-03-15'));

        $this->assertRefused(fn () => $row($second)->update(['voided_at' => null, 'voided_by_user_id' => null, 'void_reason' => null]), 'P0001');
        $this->assertRefused(fn () => $this->voidAssignment($second, $f['user']), 'P0001');
        $this->assertRefused(fn () => $row($first)->update(['effective_to' => null, 'closed_at' => null, 'closed_by_user_id' => null]), 'P0001');
        $this->assertRefused(fn () => $this->assign($f, '2026-03-01', [[$f['basic'], '130.00']], null, $second->id), 'P0001');

        // Explicit replacement on the voided start date.
        $replacement = $this->assign($f, '2026-03-01', [[$f['basic'], '125.00']]);
        $this->assertSame($replacement->id, $this->activeOn($f, '2026-03-15'));

        // Explicit reactivation of the first version's amounts as a new version.
        $this->close($replacement, '2026-04-01', $f['user']);
        $reactivation = $this->assign($f, '2026-04-01', [[$f['basic'], '100.00'], [$f['canteen'], '10.00']], null, $first->id);
        $this->forceLineCheck();

        $this->assertSame([3, 4], [$replacement->fresh()->version, $reactivation->fresh()->version]);
        $this->assertSame($first->id, $row($reactivation)->value('previous_assignment_id'));
        $this->assertSame('2026-03-01', (string) $row($first)->value('effective_to'));
        $this->assertSame($reactivation->id, $this->activeOn($f, '2026-04-15'));
    }

    public function test_versions_dates_and_episodes_are_enforced(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Dates');
        $insert = fn (array $overrides) => DB::table('employee_salary_assignments')->insert($overrides + [
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'employee_id' => $f['employee']->id,
            'employment_episode_id' => $f['episode']->id, 'version' => 1, 'effective_from' => '2026-02-01', 'currency' => 'BDT',
            'source' => 'manual', 'reason' => 'Synthetic salary', 'line_count' => 1, 'created_by_user_id' => $f['user']->id,
        ]);

        $this->assertRefused(fn () => $insert(['effective_from' => '2025-12-01']), 'P0001');
        $this->assertRefused(fn () => $insert(['version' => 2]), 'P0001');
        $this->assertRefused(fn () => $insert(['effective_to' => '2026-03-01', 'closed_at' => now(), 'closed_by_user_id' => $f['user']->id]), 'P0001');
        // PAY-M1a-F1: no source value, including 'migration', lets a new version start closed.
        $this->assertRefused(fn () => $insert(['source' => EmployeeSalaryAssignment::SOURCE_MIGRATION, 'effective_to' => '2026-03-01', 'closed_at' => now(), 'closed_by_user_id' => $f['user']->id]), 'P0001');
        $this->assertSame(0, DB::table('employee_salary_assignments')->where('company_id', $f['company']->id)->count());
        $this->assertRefused(fn () => $insert(['voided_at' => now(), 'voided_by_user_id' => $f['user']->id, 'void_reason' => 'Voided at insert']), 'P0001');
        $this->assertRefused(fn () => $insert(['currency' => 'USD']), '23514');
        $this->assertRefused(fn () => $insert(['line_count' => 0]), '23514');

        $first = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);
        $this->close($first, '2026-03-01', $f['user']);
        // On or before the latest version's start: refused by the guard (no arrears).
        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '110.00']]), 'P0001');
        $this->assertRefused(fn () => $this->assign($f, '2026-01-15', [[$f['basic'], '110.00']]), 'P0001');
        // After the latest start but inside the closed version's interval: refused by the exclusion constraint.
        $this->assertRefused(fn () => $this->assign($f, '2026-02-15', [[$f['basic'], '110.00']]), '23P01');

        $colleague = $this->assign($f, '2026-02-01', [[$f['basic'], '90.00']], null, null, $f['employee2'], $f['episode2']);
        $this->assertRefused(fn () => $this->assign($f, '2026-03-01', [[$f['basic'], '110.00']], null, $colleague->id), 'P0001');
        $this->forceLineCheck();

        $leaver = $this->salaryFixture('Synthetic PAY Leaver', '2026-01-01', '2026-06-30');
        $this->assertRefused(fn () => $this->assign($leaver, '2026-07-01', [[$leaver['basic'], '100.00']]), 'P0001');
        $this->assign($leaver, '2026-06-30', [[$leaver['basic'], '100.00']]);
        $this->forceLineCheck();
    }

    public function test_company_isolation_is_enforced_by_composite_keys(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Isolation A');
        $g = $this->salaryFixture('Synthetic PAY Isolation B');

        // A component from another company.
        $this->assertRefused(function () use ($f, $g): void {
            $assignment = $this->assign($f, '2026-02-01', [], 1);
            $this->line($assignment, $g['basic'], '100.00');
        }, '23503');
        // A line claiming the other company for this company's assignment.
        $this->assertRefused(function () use ($f, $g): void {
            $assignment = $this->assign($f, '2026-02-01', [], 1);
            EmployeeSalaryAssignmentLine::query()->create(['company_id' => $g['company']->id, 'salary_assignment_id' => $assignment->id, 'pay_component_id' => $g['basic']->id, 'monthly_amount' => '100.00']);
        }, '23503');
        // An employee from another company.
        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']], null, null, $g['employee'], $g['episode']), '23503');
        // Another employee's episode.
        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']], null, null, $f['employee'], $f['episode2']), '23503');

        $this->assertSame(0, DB::table('employee_salary_assignments')->whereIn('company_id', [$f['company']->id, $g['company']->id])->count());
    }

    public function test_a_failed_deferred_check_rolls_back_the_whole_attempt(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Rollback');
        $first = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']]);
        $this->forceLineCheck();
        $linesBefore = DB::table('employee_salary_assignment_lines')->where('company_id', $f['company']->id)->count();

        $this->assertRefused(function () use ($f, $first): void {
            $this->close($first, '2026-03-01', $f['user']);
            $this->assign($f, '2026-03-01', [[$f['canteen'], '10.00']], null, $first->id);
            DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE');
        }, '23514');
        $this->deferLineCheck();

        $this->assertNull(DB::table('employee_salary_assignments')->where('id', $first->id)->value('effective_to'));
        $this->assertSame(1, DB::table('employee_salary_assignments')->where('company_id', $f['company']->id)->count());
        $this->assertSame($linesBefore, DB::table('employee_salary_assignment_lines')->where('company_id', $f['company']->id)->count());
    }

    public function test_lines_added_in_a_savepoint_count_and_a_rolled_back_savepoint_removes_them(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Savepoints');
        $kept = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']], 2);
        DB::transaction(fn () => $this->line($kept, $f['house'], '50.00'));
        $this->forceLineCheck();
        $this->assertSame(2, DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $kept->id)->count());

        $lost = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00']], 2, null, $f['employee2'], $f['episode2']);
        try {
            DB::transaction(function () use ($lost, $f): void {
                $this->line($lost, $f['house'], '50.00');
                throw new RuntimeException('Roll back the savepoint.');
            });
        } catch (RuntimeException) {
            // Expected: the savepoint and its line are rolled back.
        }
        $this->assertSame(1, DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $lost->id)->count());
        $this->assertRefused(fn () => DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE'), '23514');
        $this->deferLineCheck();
    }

    public function test_the_grant_constraint_keeps_every_existing_key_and_adds_manage_salary_structure(): void
    {
        $definition = (string) DB::selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'attendance_payroll_action_grants_action_chk'")->def;
        $keys = [
            'finalize_attendance_period', 'reopen_attendance_period', 'handoff_attendance_period', 'review_missing_punch',
            'consume_attendance_handoff', 'manage_attendance_setup', 'manage_roster', 'resolve_attendance_leave_conflict',
            'approve_initial_employment_facts', 'review_punch_attribution', 'manage_salary_structure',
        ];
        foreach ($keys as $key) {
            $this->assertStringContainsString("'".$key."'", $definition, $key);
        }
        // PAY-M2A-S2 appends manage_payroll_policy after the existing keys; ATT-FIX-01C then appends decide_attendance_correction.
        $this->assertSame([...$keys, 'manage_payroll_policy', 'decide_attendance_correction'], AttendancePayrollActionGrant::ACTIONS);

        $f = $this->salaryFixture('Synthetic PAY Grant');
        // Scoped to the synthetic company: nothing grants the new key automatically.
        $this->assertSame(0, DB::table('attendance_payroll_action_grants')->where('company_id', $f['company']->id)->where('action_key', AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE)->count());
        DB::table('attendance_payroll_action_grants')->insert(['user_id' => $f['user']->id, 'company_id' => $f['company']->id, 'action_key' => AttendancePayrollActionGrant::MANAGE_SALARY_STRUCTURE, 'authorized_at' => now()]);
        $this->assertRefused(fn () => DB::table('attendance_payroll_action_grants')->insert(['user_id' => $f['user']->id, 'company_id' => $f['company']->id, 'action_key' => 'manage_everything', 'authorized_at' => now()]), '23514');
    }

    // ---------------------------------------------------------------------
    // PAY-M1b-1: three-level salary-head hierarchy (NOT VERIFIED until PAY-M1b-1T)
    // ---------------------------------------------------------------------

    public function test_the_hierarchy_schema_objects_are_present(): void
    {
        $constraints = collect(DB::select("select conname, contype, pg_get_constraintdef(oid) as def from pg_constraint where conrelid in ('pay_component_subcategories'::regclass, 'pay_components'::regclass, 'employee_salary_assignment_lines'::regclass)"))->keyBy('conname');
        foreach ([
            'pay_component_subcategories_kind_chk', 'pay_component_subcategories_code_chk', 'pay_component_subcategories_name_chk',
            'pay_component_subcategories_display_order_chk', 'pay_component_subcategories_deactivation_chk',
            'pay_components_purpose_chk', 'pay_components_payroll_usage_chk', 'pay_components_purpose_mapping_chk', 'pay_components_non_recurring_fixed_chk',
            'employee_salary_assignment_lines_usage_chk',
        ] as $check) {
            $this->assertSame('c', $constraints[$check]->contype, $check);
        }
        foreach (['pay_component_subcategories_company_code_unique', 'pay_component_subcategories_company_id_id_kind_unique', 'pay_components_company_id_id_usage_unique'] as $unique) {
            $this->assertSame('u', $constraints[$unique]->contype, $unique);
        }
        $this->assertSame('f', $constraints['pay_components_subcategory_fkey']->contype);
        $this->assertStringContainsString('(company_id, subcategory_id, kind)', $constraints['pay_components_subcategory_fkey']->def);
        $this->assertSame('f', $constraints['employee_salary_assignment_lines_component_usage_fkey']->contype);
        $this->assertStringContainsString('(company_id, pay_component_id, payroll_usage)', $constraints['employee_salary_assignment_lines_component_usage_fkey']->def);
        // The PAY-M1a line foreign key and the earning/deduction CHECK are still in place.
        $this->assertSame('f', $constraints['employee_salary_assignment_lines_component_fkey']->contype);
        $this->assertSame('c', $constraints['pay_components_kind_chk']->contype);

        $triggers = collect(DB::select("select tgname, tgenabled from pg_trigger where not tgisinternal and tgrelid in ('pay_component_subcategories'::regclass, 'pay_components'::regclass, 'employee_salary_assignments'::regclass, 'employee_salary_assignment_lines'::regclass)"))->keyBy('tgname');
        foreach ([
            'pay_component_subcategories_guard_row', 'pay_component_subcategories_guard_truncate',
            'pay_components_guard_row', 'pay_components_guard_truncate',
            'employee_salary_assignments_guard_row', 'employee_salary_assignments_guard_truncate',
            'employee_salary_assignment_lines_guard_row', 'employee_salary_assignment_lines_guard_truncate',
            self::CHECK,
        ] as $trigger) {
            $this->assertSame('O', $triggers[$trigger]->tgenabled, $trigger);
        }
        $default = DB::selectOne("select column_default from information_schema.columns where table_name = 'employee_salary_assignment_lines' and column_name = 'payroll_usage'")->column_default;
        $this->assertStringContainsString('recurring_salary', (string) $default);
    }

    public function test_subcategories_are_validated_unique_per_company_and_frozen(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Subcategories');
        $insert = fn (array $overrides) => DB::table('pay_component_subcategories')->insert($overrides + [
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'kind' => 'earning', 'code' => 'BONUS',
            'name' => 'Bonus', 'created_by_user_id' => $f['user']->id,
        ]);

        $this->assertRefused(fn () => $insert(['code' => 'bad code']), '23514');
        $this->assertRefused(fn () => $insert(['kind' => 'employer_contribution']), '23514');
        $this->assertRefused(fn () => $insert(['name' => ' ']), '23514');
        $this->assertRefused(fn () => $insert(['code' => 'ALLOWANCE']), '23505');
        $this->assertRefused(fn () => $insert(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $f['user']->id]), 'P0001');

        $other = $this->salaryFixture('Synthetic PAY Subcategories Other');
        $this->assertSame('ALLOWANCE', $other['allowances']->code);

        $row = fn () => DB::table('pay_component_subcategories')->where('id', $f['allowances']->id);
        $this->assertRefused(fn () => $row()->update(['code' => 'ALLOWANCES']), 'P0001');
        $this->assertRefused(fn () => $row()->update(['kind' => 'deduction']), 'P0001');
        $this->assertRefused(fn () => $row()->update(['company_id' => $other['company']->id]), 'P0001');

        $row()->update(['name' => 'Allowances', 'display_order' => 2]);
        $this->assertSame('Allowances', $row()->value('name'));
        $row()->update(['active' => false, 'deactivated_at' => now(), 'deactivated_by_user_id' => $f['user']->id]);
        $this->assertRefused(fn () => $row()->update(['active' => true, 'deactivated_at' => null, 'deactivated_by_user_id' => null]), 'P0001');
        $this->assertRefused(fn () => $row()->delete(), 'P0001');
        $this->assertRefused(fn () => DB::statement('TRUNCATE pay_component_subcategories CASCADE'), 'P0001');
    }

    public function test_purpose_fixes_kind_and_payroll_usage(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Purposes');
        $insert = fn (array $overrides) => DB::table('pay_components')->insert($overrides + [
            'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'code' => 'HEAD_'.strtoupper(Str::random(6)),
            'name' => 'Head', 'calculation' => 'fixed_monthly', 'created_by_user_id' => $f['user']->id,
        ]);
        $subcategoryFor = fn (string $kind) => $kind === PayComponent::KIND_EARNING ? $f['allowances']->id : $f['deductions']->id;

        // Every approved purpose with its kind and usage is accepted.
        foreach (PayComponent::PURPOSES as $purpose => [$kind, $usage]) {
            $insert(['subcategory_id' => $subcategoryFor($kind), 'kind' => $kind, 'purpose' => $purpose, 'payroll_usage' => $usage]);
        }
        $this->assertSame(3 + count(PayComponent::PURPOSES), DB::table('pay_components')->where('company_id', $f['company']->id)->count());

        // Usage cannot be chosen independently of the purpose.
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'bonus', 'payroll_usage' => 'recurring_salary']), '23514');
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'overtime', 'payroll_usage' => 'recurring_salary']), '23514');
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'fixed_pay', 'payroll_usage' => 'classification_only']), '23514');
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['deductions']->id, 'kind' => 'deduction', 'purpose' => 'loan_recovery', 'payroll_usage' => 'recurring_salary']), '23514');
        // Purpose fixes the kind.
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['deductions']->id, 'kind' => 'deduction', 'purpose' => 'allowance', 'payroll_usage' => 'recurring_salary']), '23514');
        // Unknown purpose or usage values.
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'commission', 'payroll_usage' => 'recurring_salary']), '23514');
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'fixed_pay', 'payroll_usage' => 'monthly']), '23514');
        // A non-recurring head must use the fixed calculation.
        $this->assertRefused(fn () => $insert(['subcategory_id' => $f['allowances']->id, 'kind' => 'earning', 'purpose' => 'overtime', 'payroll_usage' => 'approved_flat_input', 'calculation' => 'prorated_by_payable_days']), '23514');
    }

    public function test_heads_must_belong_to_a_subcategory_of_the_same_company_and_kind(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Head Subcategory A');
        $g = $this->salaryFixture('Synthetic PAY Head Subcategory B');

        // A deduction head under an earning subcategory.
        $this->assertRefused(fn () => $this->payComponent($f['company'], $f['user'], $f['allowances'], 'UNIFORM', 'fixed_deduction', PayComponent::CALCULATION_FIXED_MONTHLY), '23503');
        // An earning head under another company's earning subcategory.
        $this->assertRefused(fn () => $this->payComponent($f['company'], $f['user'], $g['allowances'], 'CONVEYANCE', 'allowance', PayComponent::CALCULATION_FIXED_MONTHLY), '23503');
        // The correct pairing is accepted.
        $head = $this->payComponent($f['company'], $f['user'], $f['allowances'], 'CONVEYANCE', 'allowance', PayComponent::CALCULATION_FIXED_MONTHLY);
        $this->assertSame($f['allowances']->id, $head->fresh()->subcategory_id);
        $this->assertSame(PayComponent::USAGE_RECURRING_SALARY, $head->fresh()->payroll_usage);
    }

    public function test_purpose_usage_and_subcategory_cannot_change(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Frozen Purpose');
        $otherEarnings = $this->paySubcategory($f['company'], $f['user'], 'OTHER_EARNINGS', PayComponent::KIND_EARNING);
        $basic = fn () => DB::table('pay_components')->where('id', $f['basic']->id);

        $this->assertRefused(fn () => $basic()->update(['purpose' => 'allowance']), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['payroll_usage' => 'classification_only']), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['subcategory_id' => $otherEarnings->id]), 'P0001');
        $this->assertRefused(fn () => $basic()->update(['purpose' => 'bonus', 'payroll_usage' => 'classification_only', 'calculation' => 'fixed_monthly']), 'P0001');
        $this->assertSame(['fixed_pay', 'recurring_salary', $f['fixedSalary']->id], [$basic()->value('purpose'), $basic()->value('payroll_usage'), $basic()->value('subcategory_id')]);
    }

    public function test_only_recurring_salary_heads_can_be_monthly_salary_lines(): void
    {
        $f = $this->salaryFixture('Synthetic PAY Line Eligibility');
        $bonuses = $this->paySubcategory($f['company'], $f['user'], 'BONUS', PayComponent::KIND_EARNING);
        $overtime = $this->paySubcategory($f['company'], $f['user'], 'OVERTIME', PayComponent::KIND_EARNING);
        $loans = $this->paySubcategory($f['company'], $f['user'], 'LOAN_RECOVERY', PayComponent::KIND_DEDUCTION);
        $statutory = $this->paySubcategory($f['company'], $f['user'], 'STATUTORY', PayComponent::KIND_DEDUCTION);
        $excluded = [
            'bonus' => $this->payComponent($f['company'], $f['user'], $bonuses, 'EID_BONUS', 'bonus', PayComponent::CALCULATION_FIXED_MONTHLY),
            'overtime' => $this->payComponent($f['company'], $f['user'], $overtime, 'OT_PAYMENT', 'overtime', PayComponent::CALCULATION_FIXED_MONTHLY),
            'loan_recovery' => $this->payComponent($f['company'], $f['user'], $loans, 'LOAN_INSTALMENT', 'loan_recovery', PayComponent::CALCULATION_FIXED_MONTHLY),
            'statutory_deduction' => $this->payComponent($f['company'], $f['user'], $statutory, 'EMPLOYEE_PF', 'statutory_deduction', PayComponent::CALCULATION_FIXED_MONTHLY),
        ];

        // D4/D5: bonus, overtime and classification-only heads can never be monthly salary lines.
        foreach ($excluded as $head) {
            $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$head, '10.00']]), '23503');
        }
        // A bonus head named like an allowance is still refused: eligibility follows the purpose, not the name.
        $disguised = $this->payComponent($f['company'], $f['user'], $bonuses, 'SPECIAL_ALLOWANCE', 'bonus', PayComponent::CALCULATION_FIXED_MONTHLY);
        $this->assertRefused(fn () => $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$disguised, '10.00']]), '23503');
        // Direct SQL cannot claim another usage on a line.
        $this->assertRefused(function () use ($f): void {
            $assignment = $this->assign($f, '2026-02-01', [], 1);
            DB::table('employee_salary_assignment_lines')->insert([
                'id' => strtoupper((string) Str::ulid()), 'company_id' => $f['company']->id, 'salary_assignment_id' => $assignment->id,
                'pay_component_id' => $f['basic']->id, 'monthly_amount' => '100.00', 'payroll_usage' => 'classification_only',
            ]);
        }, '23514');
        $this->assertSame(0, DB::table('employee_salary_assignments')->where('company_id', $f['company']->id)->count());

        // Recurring-salary earnings and deductions are accepted, and the existing rules still apply.
        $assignment = $this->assign($f, '2026-02-01', [[$f['basic'], '100.00'], [$f['house'], '20.00'], [$f['canteen'], '5.00']]);
        $this->forceLineCheck();
        $this->assertSame(['recurring_salary'], DB::table('employee_salary_assignment_lines')->where('salary_assignment_id', $assignment->id)->distinct()->pluck('payroll_usage')->all());
        $this->assertRefused(fn () => $this->line($assignment, $excluded['bonus'], '1.00'), 'P0001');
    }

    public function test_the_hierarchy_migration_refuses_existing_salary_data(): void
    {
        // The fixture creates pay components, so the PAY-M1b-1 precondition must refuse before changing anything.
        $f = $this->salaryFixture('Synthetic PAY Migration Precondition');
        $subcategoriesBefore = DB::table('pay_component_subcategories')->count();
        $migration = require base_path('database/migrations/2026_11_20_090000_add_salary_head_hierarchy.php');

        $this->assertRefused(fn () => $migration->up(), 'P0001');

        $this->assertSame($subcategoriesBefore, DB::table('pay_component_subcategories')->count());
        $this->assertSame(3, DB::table('pay_components')->where('company_id', $f['company']->id)->count());
    }

    /**
     * A synthetic company with its user, two employees with open episodes, three
     * subcategories (PAY-M1b-1) and three recurring-salary components.
     *
     * @return array<string, mixed>
     */
    private function salaryFixture(string $name, string $joining = '2026-01-01', ?string $lastWorking = null): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);
        $employee = $this->employee($company, strtoupper(Str::random(8)));
        $employee2 = $this->employee($company, strtoupper(Str::random(8)));
        $fixedSalary = $this->paySubcategory($company, $user, 'FIXED_SALARY', PayComponent::KIND_EARNING);
        $allowances = $this->paySubcategory($company, $user, 'ALLOWANCE', PayComponent::KIND_EARNING);
        $deductions = $this->paySubcategory($company, $user, 'DEDUCTION', PayComponent::KIND_DEDUCTION);

        return [
            'company' => $company,
            'user' => $user,
            'employee' => $employee,
            'episode' => $this->episode($company, $employee, $joining, $lastWorking),
            'employee2' => $employee2,
            'episode2' => $this->episode($company, $employee2, $joining, null),
            'fixedSalary' => $fixedSalary,
            'allowances' => $allowances,
            'deductions' => $deductions,
            'basic' => $this->payComponent($company, $user, $fixedSalary, 'BASIC', 'fixed_pay', PayComponent::CALCULATION_PRORATED),
            'house' => $this->payComponent($company, $user, $allowances, 'HOUSE_RENT', 'allowance', PayComponent::CALCULATION_PRORATED),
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

    /** Kind and payroll usage follow the system-defined purpose (PayComponent::PURPOSES mirrors the database CHECK). */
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
     * @param  list<array{0: PayComponent, 1: string}>  $lines
     */
    private function assign(array $f, string $from, array $lines, ?int $declared = null, ?string $previousId = null, ?Employee $employee = null, ?EmploymentEpisode $episode = null): EmployeeSalaryAssignment
    {
        $employee ??= $f['employee'];
        $episode ??= $f['episode'];
        $version = (int) DB::table('employee_salary_assignments')->where('company_id', $f['company']->id)->where('employee_id', $employee->id)->max('version') + 1;
        $assignment = EmployeeSalaryAssignment::query()->create([
            'company_id' => $f['company']->id,
            'employee_id' => $employee->id,
            'employment_episode_id' => $episode->id,
            'version' => $version,
            'previous_assignment_id' => $previousId,
            'effective_from' => $from,
            'currency' => EmployeeSalaryAssignment::CURRENCY_BDT,
            'source' => EmployeeSalaryAssignment::SOURCE_MANUAL,
            'reason' => 'Synthetic salary',
            'line_count' => $declared ?? count($lines),
            'created_by_user_id' => $f['user']->id,
        ]);
        foreach ($lines as [$component, $amount]) {
            $this->line($assignment, $component, $amount);
        }

        return $assignment;
    }

    private function line(EmployeeSalaryAssignment $assignment, PayComponent $component, string $amount): EmployeeSalaryAssignmentLine
    {
        return EmployeeSalaryAssignmentLine::query()->create([
            'company_id' => $assignment->company_id,
            'salary_assignment_id' => $assignment->id,
            'pay_component_id' => $component->id,
            'monthly_amount' => $amount,
        ]);
    }

    private function close(EmployeeSalaryAssignment $assignment, string $effectiveTo, User $user): void
    {
        DB::table('employee_salary_assignments')->where('id', $assignment->id)->update([
            'effective_to' => $effectiveTo,
            'closed_at' => now(),
            'closed_by_user_id' => $user->id,
        ]);
    }

    private function voidAssignment(EmployeeSalaryAssignment $assignment, User $user): void
    {
        DB::table('employee_salary_assignments')->where('id', $assignment->id)->update([
            'voided_at' => now(),
            'voided_by_user_id' => $user->id,
            'void_reason' => 'Synthetic data-entry mistake',
        ]);
    }

    /**
     * @param  array<string, mixed>  $f
     */
    private function activeOn(array $f, string $date): ?string
    {
        return DB::table('employee_salary_assignments')
            ->where('company_id', $f['company']->id)
            ->where('employee_id', $f['employee']->id)
            ->whereNull('voided_at')
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $date))
            ->value('id');
    }

    /** Runs the deferred line check now (it must pass), then restores deferral. */
    private function forceLineCheck(): void
    {
        DB::statement('SET CONSTRAINTS '.self::CHECK.' IMMEDIATE');
        $this->deferLineCheck();
    }

    private function deferLineCheck(): void
    {
        DB::statement('SET CONSTRAINTS '.self::CHECK.' DEFERRED');
    }
}
