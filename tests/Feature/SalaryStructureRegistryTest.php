<?php

namespace Tests\Feature;

use App\Audit\EmployeeAuditTrail;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\PayComponent;
use App\Models\PaySubcategory;
use App\Models\User;
use App\Payroll\SalaryDatabaseErrors;
use App\Payroll\SalaryStructureRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\EmployeeDatabaseTestCase;

/**
 * PAY-M1b-2A service tests for SalaryStructureRegistry and SalaryDatabaseErrors.
 *
 * NOT VERIFIED: authored at Gate PAY-M1b-2A and not run. They need the PAY-M1a
 * and PAY-M1b-1 migrations (applied to proedge_new_hrms_test, batches 28 and
 * 29) and a separately authorized test gate. Synthetic companies only; every
 * test runs in a rolled-back transaction.
 */
class SalaryStructureRegistryTest extends EmployeeDatabaseTestCase
{
    use LeaveFixtures;

    public function test_subcategories_are_created_listed_per_company_and_audited(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Subcategories');
        [$other] = $this->company('Synthetic SSR Subcategories Other');
        $this->actingAs($user);

        $created = $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'ALLOWANCE', 'name' => ' Allowances ', 'display_order' => '2']);

        $this->assertSame(['earning', 'ALLOWANCE', 'Allowances', 2, true, $user->id], [$created->kind, $created->code, $created->name, $created->display_order, $created->active, $created->created_by_user_id]);
        $this->assertSame([$created->id], $this->registry()->subcategories($company->id)->pluck('id')->all());
        $this->assertSame([], $this->registry()->subcategories($other->id)->pluck('id')->all());
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $created->id)->sole();
        $this->assertSame([AuditEvent::SUBJECT_PAY_SUBCATEGORY, AuditEvent::ACTION_PAY_SUBCATEGORY_CREATED, $user->id], [$audit->subject_kind, $audit->action_kind, $audit->acting_user_id]);
    }

    public function test_subcategory_input_is_validated_and_codes_are_unique_per_company(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Subcategory Rules');
        [$other] = $this->company('Synthetic SSR Subcategory Rules Other');
        $this->actingAs($user);
        $valid = ['kind' => 'earning', 'code' => 'BONUS', 'name' => 'Bonus'];

        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['kind' => 'employer_contribution'] + $valid), 'kind');
        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['code' => 'bonus'] + $valid), 'code');
        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['name' => '  '] + $valid), 'name');
        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['display_order' => -1] + $valid), 'display_order');

        $this->registry()->createSubcategory($company->id, $valid);
        // The duplicate reaches the database unique key and is translated safely.
        $this->refused(fn () => $this->registry()->createSubcategory($company->id, $valid), 'code');
        $this->assertSame(1, AuditEvent::query()->where('company_id', $company->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_CREATED)->count());
        // The same code is allowed in another company.
        $this->actingAs($user);
        $this->assertSame('BONUS', $this->registry()->createSubcategory($other->id, $valid)->code);
    }

    public function test_input_can_never_supply_company_creator_kind_usage_or_activation(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Prohibited');
        $this->actingAs($user);
        $subcategory = $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'FIXED', 'name' => 'Fixed']);
        $head = ['subcategory_id' => $subcategory->id, 'code' => 'BASIC', 'name' => 'Basic', 'purpose' => 'fixed_pay'];

        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'X1', 'name' => 'X', 'company_id' => $company->id]), 'company_id');
        $this->refused(fn () => $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'X1', 'name' => 'X', 'active' => false]), 'active');
        foreach (['company_id' => $company->id, 'kind' => 'earning', 'payroll_usage' => 'recurring_salary', 'created_by_user_id' => $user->id, 'active' => true, 'created_at' => now()] as $field => $value) {
            $this->refused(fn () => $this->registry()->createHead($company->id, $head + [$field => $value]), $field);
        }
        $this->assertSame(0, PayComponent::query()->where('company_id', $company->id)->count());
    }

    public function test_heads_derive_kind_and_usage_from_their_purpose(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Purposes');
        $this->actingAs($user);
        $earnings = $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'EARNINGS', 'name' => 'Earnings']);
        $deductions = $this->registry()->createSubcategory($company->id, ['kind' => 'deduction', 'code' => 'DEDUCTIONS', 'name' => 'Deductions']);

        $index = 0;
        foreach (PayComponent::PURPOSES as $purpose => [$kind, $usage]) {
            $index++;
            $head = $this->registry()->createHead($company->id, [
                'subcategory_id' => $kind === 'earning' ? $earnings->id : $deductions->id,
                'code' => 'HEAD_'.$index, 'name' => 'Head '.$index, 'purpose' => $purpose,
            ]);
            $this->assertSame([$kind, $usage, PayComponent::CALCULATION_FIXED_MONTHLY, $user->id], [$head->kind, $head->payroll_usage, $head->calculation, $head->created_by_user_id], $purpose);
        }
        $prorated = $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'HOUSE_RENT', 'name' => 'House rent', 'purpose' => 'allowance', 'calculation' => 'prorated_by_payable_days']);
        $this->assertSame(PayComponent::CALCULATION_PRORATED, $prorated->calculation);

        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'OT_PAY', 'name' => 'OT', 'purpose' => 'overtime', 'calculation' => 'prorated_by_payable_days']), 'calculation');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'EID', 'name' => 'Eid', 'purpose' => 'bonus', 'calculation' => 'prorated_by_payable_days']), 'calculation');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $deductions->id, 'code' => 'CANTEEN', 'name' => 'Canteen', 'purpose' => 'fixed_deduction', 'calculation' => 'prorated_by_payable_days']), 'calculation');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'COMMISSION', 'name' => 'Commission', 'purpose' => 'commission']), 'purpose');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'CALC', 'name' => 'Calc', 'purpose' => 'allowance', 'calculation' => 'formula']), 'calculation');
    }

    public function test_heads_need_an_active_subcategory_of_this_company_and_main_category(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Head Subcategory');
        [$other, $otherUser] = $this->company('Synthetic SSR Head Subcategory Other');
        $this->actingAs($otherUser);
        $foreign = $this->registry()->createSubcategory($other->id, ['kind' => 'earning', 'code' => 'FIXED', 'name' => 'Fixed']);
        $this->actingAs($user);
        $earnings = $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'FIXED', 'name' => 'Fixed']);
        $closed = $this->registry()->createSubcategory($company->id, ['kind' => 'earning', 'code' => 'CLOSED', 'name' => 'Closed']);
        $this->registry()->deactivateSubcategory($company->id, $closed->id, 'Synthetic restructuring');

        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $foreign->id, 'code' => 'BASIC', 'name' => 'Basic', 'purpose' => 'fixed_pay']), 'subcategory_id');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $earnings->id, 'code' => 'CANTEEN', 'name' => 'Canteen', 'purpose' => 'fixed_deduction']), 'subcategory_id');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $closed->id, 'code' => 'BASIC', 'name' => 'Basic', 'purpose' => 'fixed_pay']), 'subcategory_id');
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => 'not-an-id', 'code' => 'BASIC', 'name' => 'Basic', 'purpose' => 'fixed_pay']), 'subcategory_id');
        $this->assertSame(0, PayComponent::query()->where('company_id', $company->id)->count());
    }

    public function test_only_name_and_display_order_can_be_updated_and_changes_are_audited(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Updates');
        [$other, $otherUser] = $this->company('Synthetic SSR Updates Other');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');

        $updated = $this->registry()->updateHead($company->id, $head->id, ['name' => 'Basic salary', 'display_order' => 3]);
        $this->assertSame(['Basic salary', 3], [$updated->name, $updated->display_order]);
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $head->id)->where('action_kind', AuditEvent::ACTION_PAY_COMPONENT_UPDATED)->sole();
        $this->assertSame(['name' => 'Synthetic BASIC', 'display_order' => 0], $audit->previous_value);
        $this->assertSame(['name' => 'Basic salary', 'display_order' => 3], $audit->new_value);

        // No change, no audit event.
        $this->registry()->updateHead($company->id, $head->id, ['name' => 'Basic salary']);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $head->id)->where('action_kind', AuditEvent::ACTION_PAY_COMPONENT_UPDATED)->count());

        foreach (['code' => 'BASIC2', 'purpose' => 'allowance', 'subcategory_id' => $head->subcategory_id, 'kind' => 'deduction', 'payroll_usage' => 'classification_only', 'calculation' => 'prorated_by_payable_days', 'active' => false] as $field => $value) {
            $this->refused(fn () => $this->registry()->updateHead($company->id, $head->id, [$field => $value]), $field);
        }
        $this->refused(fn () => $this->registry()->updateHead($company->id, $head->id, []), 'request');
        $this->refused(fn () => $this->registry()->updateHead($company->id, $head->id, ['name' => '']), 'name');
        // Another company cannot update it.
        $this->actingAs($otherUser);
        $this->refused(fn () => $this->registry()->updateHead($other->id, $head->id, ['name' => 'Hijacked']), 'head_id');
        $this->assertSame('Basic salary', PayComponent::query()->find($head->id)->name);
    }

    /** PAY-M1c-3A (D-M1c-01): subcategory name and display-order correction. */
    public function test_subcategory_name_and_display_order_can_be_corrected_with_audit_also_when_inactive(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Subcategory Updates');
        [$other, $otherUser] = $this->company('Synthetic SSR Subcategory Updates Other');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');
        $subcategory = PaySubcategory::query()->findOrFail($head->subcategory_id);

        $updated = $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => 'Fixed salary', 'display_order' => 4]);
        $this->assertSame(['Fixed salary', 4, 'SUB_BASIC', PayComponent::KIND_EARNING, true], [$updated->name, $updated->display_order, $updated->code, $updated->kind, $updated->active]);
        $audit = AuditEvent::query()->where('company_id', $company->id)->where('subject_id', $subcategory->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED)->sole();
        $this->assertSame([AuditEvent::SUBJECT_PAY_SUBCATEGORY, $user->id], [$audit->subject_kind, $audit->acting_user_id]);
        $this->assertSame(['name' => 'Sub BASIC', 'display_order' => 0], $audit->previous_value);
        $this->assertSame(['name' => 'Fixed salary', 'display_order' => 4], $audit->new_value);
        // The salary head keeps its link and is not changed.
        $this->assertSame([$subcategory->id, 'Synthetic BASIC'], [$head->refresh()->subcategory_id, $head->name]);

        // No change, no audit event.
        $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => 'Fixed salary', 'display_order' => 4]);
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $subcategory->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED)->count());

        foreach (['code' => 'OTHER', 'kind' => 'deduction', 'active' => true, 'company_id' => $other->id, 'deactivated_at' => null, 'created_by_user_id' => $user->id] as $field => $value) {
            $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, [$field => $value]), $field);
        }
        $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, []), 'request');
        $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => '  ']), 'name');
        $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => str_repeat('N', 121)]), 'name');
        $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, ['display_order' => -1]), 'display_order');
        $this->refused(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, ['display_order' => 1.5]), 'display_order');

        // An inactive subcategory can be corrected and stays inactive.
        $this->registry()->deactivateSubcategory($company->id, $subcategory->id, 'Synthetic retirement');
        $inactive = $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => 'Retired fixed salary']);
        $this->assertSame(['Retired fixed salary', false], [$inactive->name, $inactive->active]);
        $this->assertNotNull($inactive->deactivated_at);
        $this->assertSame(2, AuditEvent::query()->where('subject_id', $subcategory->id)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_UPDATED)->count());

        // Another company cannot correct it.
        $this->actingAs($otherUser);
        $this->refused(fn () => $this->registry()->updateSubcategory($other->id, $subcategory->id, ['name' => 'Hijacked']), 'subcategory_id');
        $this->assertSame('Retired fixed salary', PaySubcategory::query()->findOrFail($subcategory->id)->name);
    }

    public function test_deactivation_is_one_way_needs_a_reason_and_never_cascades(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Deactivation');
        [$other, $otherUser] = $this->company('Synthetic SSR Deactivation Other');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');
        $subcategoryId = $head->subcategory_id;

        $this->refused(fn () => $this->registry()->deactivateHead($company->id, $head->id, '   '), 'reason');
        $this->actingAs($otherUser);
        $this->refused(fn () => $this->registry()->deactivateHead($other->id, $head->id, 'Foreign'), 'head_id');
        $this->refused(fn () => $this->registry()->deactivateSubcategory($other->id, $subcategoryId, 'Foreign'), 'subcategory_id');
        $this->actingAs($user);

        // Deactivating the subcategory leaves its head active (no cascade) and is audited with the count.
        $subcategory = $this->registry()->deactivateSubcategory($company->id, $subcategoryId, 'Synthetic restructuring');
        $this->assertFalse($subcategory->active);
        $this->assertSame($user->id, $subcategory->deactivated_by_user_id);
        $this->assertTrue(PayComponent::query()->find($head->id)->active);
        $subAudit = AuditEvent::query()->where('subject_id', $subcategoryId)->where('action_kind', AuditEvent::ACTION_PAY_SUBCATEGORY_DEACTIVATED)->sole();
        $this->assertSame(['Synthetic restructuring', 1], [$subAudit->reason, $subAudit->new_value['active_heads_left_unchanged']]);
        $this->refused(fn () => $this->registry()->deactivateSubcategory($company->id, $subcategoryId, 'Again'), 'subcategory_id');

        $deactivated = $this->registry()->deactivateHead($company->id, $head->id, 'Synthetic replacement');
        $this->assertFalse($deactivated->active);
        $this->assertNotNull($deactivated->deactivated_at);
        $this->refused(fn () => $this->registry()->deactivateHead($company->id, $head->id, 'Again'), 'head_id');
        $headAudit = AuditEvent::query()->where('subject_id', $head->id)->where('action_kind', AuditEvent::ACTION_PAY_COMPONENT_DEACTIVATED)->sole();
        $this->assertSame([['active' => true], ['active' => false], 'Synthetic replacement'], [$headAudit->previous_value, $headAudit->new_value, $headAudit->reason]);
        // Nothing was deleted.
        $this->assertTrue(PayComponent::query()->whereKey($head->id)->exists());
        $this->assertTrue(PaySubcategory::query()->whereKey($subcategoryId)->exists());
    }

    public function test_a_failed_write_leaves_no_row_and_no_audit_event(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Rollback');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');
        $before = AuditEvent::query()->where('company_id', $company->id)->count();

        // The duplicate code fails at the database; the head insert and its audit event roll back together.
        $this->refused(fn () => $this->registry()->createHead($company->id, ['subcategory_id' => $head->subcategory_id, 'code' => 'BASIC', 'name' => 'Duplicate', 'purpose' => 'fixed_pay']), 'code');

        $this->assertSame($before, AuditEvent::query()->where('company_id', $company->id)->count());
        $this->assertSame(1, PayComponent::query()->where('company_id', $company->id)->count());
    }

    public function test_database_errors_are_translated_without_sensitive_text(): void
    {
        Log::spy();
        $errors = new SalaryDatabaseErrors;
        $sensitive = 'Failing row contains (12345.67)';

        $unique = $errors->translate($this->queryError('23505', 'ERROR:  duplicate key value violates unique constraint "pay_components_company_code_unique"'."\nDETAIL:  ".$sensitive));
        $this->assertInstanceOf(ValidationException::class, $unique);
        $this->assertArrayHasKey('code', $unique->errors());
        $this->assertSafe($unique);

        $check = $errors->translate($this->queryError('23514', 'ERROR:  new row violates check constraint "pay_components_purpose_mapping_chk"'."\nDETAIL:  ".$sensitive));
        $this->assertArrayHasKey('purpose', $check->errors());
        $this->assertSafe($check);

        $guard = $errors->translate($this->queryError('P0001', 'ERROR:  A pay component\'s company, code, kind, calculation and creation details cannot change. '.$sensitive));
        $this->assertArrayHasKey('request', $guard->errors());
        $this->assertSafe($guard);

        $conflict = $errors->translate($this->queryError('40001', 'ERROR:  could not serialize access '.$sensitive));
        $this->assertInstanceOf(ConflictHttpException::class, $conflict);
        $this->assertSafe($conflict);

        $raw = new PDOException('SQLSTATE[08006]: connection failure '.$sensitive);
        $this->assertSafe($errors->translate($raw));
    }

    /** PAY-M1b-2A-F1 (D-2A-3): unexpected failures return a generic message and reference, with restricted diagnostics. */
    public function test_unexpected_database_errors_return_a_generic_message_and_reference(): void
    {
        Log::spy();
        $errors = new SalaryDatabaseErrors;
        $sensitive = 'Failing row contains (12345.67)';

        $unexpected = $errors->translate($this->queryError('23514', 'ERROR:  new row violates check constraint "employee_salary_assignments_closed_chk"'."\nDETAIL:  ".$sensitive));

        $this->assertInstanceOf(RuntimeException::class, $unexpected);
        $this->assertSame(1, preg_match('/^'.preg_quote(SalaryDatabaseErrors::UNEXPECTED_MESSAGE, '/').' Reference: ([0-9A-HJKMNP-TV-Z]{26})\.$/', $unexpected->getMessage(), $match));
        $reference = $match[1];
        $this->assertSafe($unexpected);
        $this->assertStringNotContainsString('23514', $unexpected->getMessage());
        $this->assertStringNotContainsString('employee_salary_assignments_closed_chk', $unexpected->getMessage());
        $this->assertStringNotContainsString('constraint', $unexpected->getMessage());

        // Restricted diagnostics: exactly reference, validated SQLSTATE and an allow-listed constraint; never the exception.
        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) use ($reference): bool {
            return $message === SalaryDatabaseErrors::DIAGNOSTIC_LOG_MESSAGE
                && $context === ['reference' => $reference, 'sqlstate' => '23514', 'constraint' => 'employee_salary_assignments_closed_chk'];
        });

        // A second failure gets a different reference.
        $second = $errors->translate($this->queryError('XX000', 'ERROR:  internal error '.$sensitive));
        $this->assertNotSame($unexpected->getMessage(), $second->getMessage());
        $this->assertSafe($second);
    }

    /** PAY-M1b-2A-F1 (D-2A-3): unknown or forged constraint identifiers never reach diagnostics or the client. */
    public function test_unknown_or_forged_constraint_names_are_not_recorded(): void
    {
        Log::spy();
        $errors = new SalaryDatabaseErrors;

        // Well-formed but not a salary-schema constraint.
        $this->assertSame(['reference' => 'R1', 'sqlstate' => '23514', 'constraint' => null], $errors->diagnostics('R1', '23514', 'users_email_unique'));
        $this->assertSame(['reference' => 'R2', 'sqlstate' => '23505', 'constraint' => 'pay_components_company_code_unique'], $errors->diagnostics('R2', '23505', 'pay_components_company_code_unique'));

        // Forged identifiers: quoted text that is not a plain lower-case identifier is never extracted.
        $forged = $errors->translate($this->queryError('23514', 'ERROR:  violates check constraint "Pay_Components; DROP TABLE x" DETAIL: 12345.67'));
        $this->assertInstanceOf(RuntimeException::class, $forged);
        $this->assertSafe($forged);
        $this->assertStringNotContainsString('DROP', $forged->getMessage());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['constraint'] === null && $context['sqlstate'] === '23514');

        // An unknown name with a mapped SQLSTATE is still treated as unexpected, not as a field error.
        $unknown = $errors->translate($this->queryError('23505', 'ERROR:  duplicate key value violates unique constraint "some_other_table_key"'));
        $this->assertInstanceOf(RuntimeException::class, $unknown);
        $this->assertStringNotContainsString('some_other_table_key', $unknown->getMessage());

        // An invalid SQLSTATE is never recorded.
        $this->assertNull($errors->diagnostics('R3', null, null)['sqlstate']);
    }

    /**
     * @return array{0: Company, 1: User}
     */
    /** PAY-M1c-T3 (B): an audit failure after the subcategory change rolls the change back completely. */
    public function test_a_failed_subcategory_update_audit_rolls_back_the_change(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Audit Failure Subcategory');
        $this->actingAs($user);
        $subcategory = PaySubcategory::query()->findOrFail($this->payHead($company, 'BASIC', 'fixed_pay')->subcategory_id);
        $before = [$subcategory->name, $subcategory->display_order];
        $audits = AuditEvent::query()->where('company_id', $company->id)->count();

        $this->failingAudit(fn () => $this->registry()->updateSubcategory($company->id, $subcategory->id, ['name' => 'Changed name', 'display_order' => 7]));

        $this->assertSame($before, [$subcategory->refresh()->name, $subcategory->display_order]);
        $this->assertSame($audits, AuditEvent::query()->where('company_id', $company->id)->count());
    }

    /** PAY-M1c-T3 (B): an audit failure after the salary head change rolls the change back completely. */
    public function test_a_failed_head_update_audit_rolls_back_the_change(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Audit Failure Head');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');
        $before = [$head->name, $head->display_order];
        $audits = AuditEvent::query()->where('company_id', $company->id)->count();

        $this->failingAudit(fn () => $this->registry()->updateHead($company->id, $head->id, ['name' => 'Changed name', 'display_order' => 7]));

        $this->assertSame($before, [$head->refresh()->name, $head->display_order]);
        $this->assertSame($audits, AuditEvent::query()->where('company_id', $company->id)->count());
    }

    /** PAY-M1c-T3 (B): an audit failure after deactivation leaves the salary head active with no deactivation data. */
    public function test_a_failed_head_deactivation_audit_rolls_back_the_deactivation(): void
    {
        [$company, $user] = $this->company('Synthetic SSR Audit Failure Deactivation');
        $this->actingAs($user);
        $head = $this->payHead($company, 'BASIC', 'fixed_pay');
        $audits = AuditEvent::query()->where('company_id', $company->id)->count();

        $this->failingAudit(fn () => $this->registry()->deactivateHead($company->id, $head->id, 'Synthetic deactivation'));

        $head->refresh();
        $this->assertTrue($head->active);
        $this->assertNull($head->deactivated_at);
        $this->assertNull($head->deactivated_by_user_id);
        $this->assertSame($audits, AuditEvent::query()->where('company_id', $company->id)->count());
    }

    /** Runs $work through the real registry transaction while every audit write fails (existing fault pattern). */
    private function failingAudit(callable $work): void
    {
        $this->app->instance(EmployeeAuditTrail::class, new class extends EmployeeAuditTrail
        {
            public function record(string $companyId, string $subjectKind, string $subjectId, string $actionKind, ?array $previous, ?array $new, ?string $reason = null): AuditEvent
            {
                throw new RuntimeException('Synthetic audit failure.');
            }
        });
        try {
            $work();
            $this->fail('The synthetic audit failure did not happen.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit failure.', $exception->getMessage());
        } finally {
            $this->app->forgetInstance(EmployeeAuditTrail::class);
        }
    }

    private function company(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $user = $this->signInFor($company, false);

        return [$company, $user];
    }

    private function payHead(Company $company, string $code, string $purpose): PayComponent
    {
        [$kind] = PayComponent::PURPOSES[$purpose];
        $subcategory = $this->registry()->createSubcategory($company->id, ['kind' => $kind, 'code' => 'SUB_'.$code, 'name' => 'Sub '.$code]);

        return $this->registry()->createHead($company->id, ['subcategory_id' => $subcategory->id, 'code' => $code, 'name' => 'Synthetic '.$code, 'purpose' => $purpose]);
    }

    private function registry(): SalaryStructureRegistry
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

    private function queryError(string $state, string $driverMessage): QueryException
    {
        $pdo = new PDOException('SQLSTATE['.$state.']: '.$driverMessage);
        $pdo->errorInfo = [$state, 7, $driverMessage];

        return new QueryException('pgsql', 'insert into "pay_components" ("monthly_amount") values (?)', ['12345.67'], $pdo);
    }

    private function assertSafe(\Throwable $translated): void
    {
        $text = $translated->getMessage().' '.json_encode($translated instanceof ValidationException ? $translated->errors() : []);
        $this->assertStringNotContainsString('12345.67', $text);
        $this->assertStringNotContainsString('DETAIL', $text);
        $this->assertStringNotContainsString('Failing row', $text);
        $this->assertStringNotContainsString('insert into', $text);
        $this->assertNull($translated->getPrevious());
    }
}
