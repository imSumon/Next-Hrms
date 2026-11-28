<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\LeaveBalanceConfirmer;
use App\Models\LeavePosition;
use App\Models\LeavePositionWriter;
use App\Models\LeaveType;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Tests\EmployeeDatabaseTestCase;

/**
 * LEAVE-CORE-01 on synthetic data: confirmation by a separate company-scoped
 * confirmer, maker-checker, immutability, movement rules and balance lookup.
 */
class LeaveBalanceConfirmationTest extends EmployeeDatabaseTestCase
{
    public function test_a_confirmer_confirms_a_proposed_position_once_and_it_becomes_immutable(): void
    {
        [$company, $writer, $employee, $type] = $this->setUpCompany('Synthetic Leave Confirm');
        $positionId = $this->recordPosition($employee, $type, '2026-01-01', '2026-12-31', '10')->json('id');
        $confirmer = $this->confirmer($company);

        $this->postJson('/api/leave-positions/'.$positionId.'/confirm', ['note' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['note']);
        $confirmed = $this->postJson('/api/leave-positions/'.$positionId.'/confirm', ['note' => 'Synthetic opening verified against evidence'])
            ->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('usable_as_approved_balance', true)
            ->assertJsonPath('confirmation_actor_id', $confirmer->id)
            ->assertJsonPath('confirmation_decision', 'confirmed')
            ->assertJsonPath('recorded_by_user_id', $writer->id);
        $this->assertNotNull($confirmed->json('confirmation_recorded_at'));
        $audit = AuditEvent::query()->where('subject_id', $positionId)->where('action_kind', AuditEvent::ACTION_LEAVE_POSITION_CONFIRMED)->sole();
        $this->assertSame([$confirmer->id, 'Synthetic opening verified against evidence', 'proposed', 'confirmed'], [$audit->acting_user_id, $audit->reason, $audit->previous_value['status'], $audit->new_value['status']]);

        $this->postJson('/api/leave-positions/'.$positionId.'/confirm', ['note' => 'Again'])->assertUnprocessable()->assertJsonPath('errors.status.0', 'This leave position is already confirmed.');
        $this->actAs($writer, $company);
        $this->postJson('/api/leave-positions/'.$positionId.'/confirm', ['note' => 'Writer attempt'])->assertForbidden();
        $this->putJson('/api/leave-positions/'.$positionId, ['proposed_amount' => '12', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'source_evidence' => 'Evidence', 'stated_basis' => 'Basis', 'status' => 'proposed'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'A confirmed leave position cannot be changed. Record an adjustment movement instead.');

        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $positionId)->update(['proposed_amount' => 99]), '23514');
        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $positionId)->update(['confirmation_actor_id' => $writer->id]), '23514');
        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $positionId)->update(['confirmation_recorded_at' => now()->subYear()]), '23514');
        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $positionId)->delete(), '23514');
        $this->assertSame('10', (string) LeavePosition::query()->find($positionId)->proposed_amount);
    }

    public function test_maker_checker_and_eligibility_refuse_confirmation(): void
    {
        [$company, $writer, $employee, $type] = $this->setUpCompany('Synthetic Leave Checker');
        $own = $this->recordPosition($employee, $type, '2026-01-01', '2026-06-30', '5')->json('id');
        $edited = $this->recordPosition($employee, $type, '2026-07-01', '2026-12-31', '5')->json('id');
        $excepted = $this->recordPosition($this->employee($company, 'LC-2'), $type, '2026-01-01', '2026-12-31', '5', 'excepted')->json('id');
        $undated = $this->postJson('/api/leave-positions', ['employee_id' => $this->employee($company, 'LC-3')->id, 'leave_type_id' => $type->id, 'proposed_amount' => '5', 'period_label' => '2026', 'source_evidence' => 'Evidence', 'stated_basis' => 'Basis', 'status' => 'proposed'])->assertCreated()->json('id');
        $unknownRecorder = LeavePosition::query()->create(['company_id' => $company->id, 'employee_id' => $this->employee($company, 'LC-4')->id, 'leave_type_id' => $type->id, 'proposed_amount' => '5', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'source_evidence' => 'Loaded evidence', 'stated_basis' => 'Basis', 'status' => 'proposed'])->id;
        LeaveBalanceConfirmer::query()->insert(['company_id' => $company->id, 'user_id' => $writer->id, 'authorized_at' => now()]);

        $this->confirm($own)->assertUnprocessable()->assertJsonPath('errors.status.0', 'The confirmer must differ from the user who recorded or last changed this position.');
        $editor = $this->signInFor($company, false);
        LeavePositionWriter::query()->insert(['company_id' => $company->id, 'user_id' => $editor->id, 'authorized_at' => now()]);
        LeaveBalanceConfirmer::query()->insert(['company_id' => $company->id, 'user_id' => $editor->id, 'authorized_at' => now()]);
        $this->putJson('/api/leave-positions/'.$edited, ['proposed_amount' => '6', 'period_start' => '2026-07-01', 'period_end' => '2026-12-31', 'source_evidence' => 'Evidence', 'stated_basis' => 'Basis', 'status' => 'proposed'])
            ->assertOk()
            ->assertJsonPath('last_edited_by_user_id', $editor->id)
            ->assertJsonPath('recorded_by_user_id', $writer->id);
        $this->confirm($edited)->assertUnprocessable()->assertJsonPath('errors.status.0', 'The confirmer must differ from the user who recorded or last changed this position.');

        $this->confirmer($company);
        $this->confirm($excepted)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Only a proposed leave position can be confirmed.');
        $this->confirm($undated)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Record explicit period start and end dates before confirmation.');
        $this->confirm($unknownRecorder)->assertUnprocessable()->assertJsonPath('errors.status.0', 'The recorder of this position is unknown, so maker-checker separation cannot be verified.');
        $this->confirm($own)->assertOk();
        $this->confirm($edited)->assertOk();

        $direct = $this->recordAs($writer, $company, $this->employee($company, 'LC-5'), $type);
        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $direct)->update(['status' => 'confirmed', 'confirmation_recorded_at' => now(), 'confirmation_actor_id' => $writer->id, 'confirmation_decision' => 'confirmed', 'confirmation_note' => 'Self']), '23514');
        $outsider = User::query()->create(['name' => 'Synthetic Outsider', 'email' => 'outsider-'.strtolower($direct).'@example.test', 'password' => 'synthetic-passphrase-1']);
        $this->assertRefused(fn () => DB::table('leave_positions')->where('id', $direct)->update(['status' => 'confirmed', 'confirmation_recorded_at' => now(), 'confirmation_actor_id' => $outsider->id, 'confirmation_decision' => 'confirmed', 'confirmation_note' => 'No grant']), '42501');
        $this->assertRefused(fn () => DB::table('leave_positions')->insert(['id' => strtoupper((string) Str::ulid()), 'company_id' => $company->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'proposed_amount' => 1, 'period_start' => '2027-01-01', 'period_end' => '2027-12-31', 'source_evidence' => 'E', 'stated_basis' => 'B', 'status' => 'confirmed', 'recorded_by_user_id' => $writer->id, 'confirmation_recorded_at' => now(), 'confirmation_actor_id' => $outsider->id, 'confirmation_decision' => 'confirmed', 'confirmation_note' => 'Direct', 'created_at' => now(), 'updated_at' => now()]), '23514');
    }

    public function test_overlapping_confirmed_periods_for_the_same_employee_and_type_are_refused(): void
    {
        [$company, $writer, $employee, $type] = $this->setUpCompany('Synthetic Leave Overlap');
        $otherType = LeaveType::query()->create(['company_id' => $company->id, 'name' => 'Synthetic Other Type', 'status' => 'Active']);
        $first = $this->recordPosition($employee, $type, '2026-01-01', '2026-12-31', '10')->json('id');
        $overlapping = $this->recordPosition($employee, $type, '2026-12-31', '2027-12-30', '10')->json('id');
        $adjacent = $this->recordPosition($employee, $type, '2027-01-01', '2027-12-31', '10')->json('id');
        $otherTypeId = $this->recordPosition($employee, $otherType, '2026-01-01', '2026-12-31', '3')->json('id');
        $this->confirmer($company);

        $this->confirm($first)->assertOk();
        $this->confirm($overlapping)->assertUnprocessable()->assertJsonPath('errors.period_start.0', 'A confirmed position for this employee and leave type already covers part of this period.');
        $this->confirm($adjacent)->assertOk();
        $this->confirm($otherTypeId)->assertOk();
        $this->assertSame('proposed', LeavePosition::query()->find($overlapping)->status);
    }

    public function test_confirmed_balance_counts_only_post_confirmation_credits_and_debits(): void
    {
        [$company, $writer, $employee, $type] = $this->setUpCompany('Synthetic Leave Balance');
        $positionId = $this->recordPosition($employee, $type, '2026-01-01', '2026-12-31', '10')->json('id');
        $evidence = $this->postJson('/api/leave-positions/'.$positionId.'/movements', ['amount' => '4', 'direction' => 'legacy usage statement'])->assertCreated()->assertJsonPath('counts_toward_balance', false)->json('id');
        $this->balance($employee, $type, '2026-06-01')->assertOk()->assertJsonPath('confirmed', false)->assertJsonPath('balance', null);
        $this->confirmer($company);
        $this->confirm($positionId)->assertOk();
        $this->actAs($writer, $company);

        $this->movement($positionId, ['amount' => '1', 'direction' => 'adjustment'])->assertUnprocessable()->assertJsonValidationErrors(['direction']);
        $this->movement($positionId, ['amount' => '0', 'direction' => 'credit', 'reason' => 'Zero'])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->movement($positionId, ['amount' => '1', 'direction' => 'credit'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->movement($positionId, ['amount' => '4', 'direction' => 'credit', 'reason' => 'Undo legacy', 'reverses_movement_id' => $evidence])->assertUnprocessable()->assertJsonPath('errors.reverses_movement_id.0', 'A movement recorded before confirmation cannot be reversed after confirmation. Record an adjustment instead.');
        $credit = $this->movement($positionId, ['amount' => '2', 'direction' => 'credit', 'reason' => 'Synthetic HR adjustment'])->assertCreated()->assertJsonPath('counts_toward_balance', true)->json('id');
        $debit = $this->movement($positionId, ['amount' => '1.5', 'direction' => 'debit', 'reason' => 'Synthetic correction'])->assertCreated()->json('id');
        $this->movement($positionId, ['amount' => '1.5', 'direction' => 'debit', 'reason' => 'Wrong direction', 'reverses_movement_id' => $debit])->assertUnprocessable()->assertJsonPath('errors.reverses_movement_id.0', 'A reversal must have the opposite direction of the reversed movement.');
        $this->movement($positionId, ['amount' => '1', 'direction' => 'credit', 'reason' => 'Wrong amount', 'reverses_movement_id' => $debit])->assertUnprocessable()->assertJsonPath('errors.reverses_movement_id.0', 'A reversal must have the same amount as the reversed movement.');
        $reversal = $this->movement($positionId, ['amount' => '1.5', 'direction' => 'credit', 'reason' => 'Synthetic correction withdrawn', 'reverses_movement_id' => $debit])->assertCreated()->json('id');
        $this->movement($positionId, ['amount' => '1.5', 'direction' => 'credit', 'reason' => 'Twice', 'reverses_movement_id' => $debit])->assertUnprocessable()->assertJsonPath('errors.reverses_movement_id.0', 'This movement has already been reversed.');
        $this->movement($positionId, ['amount' => '1.5', 'direction' => 'debit', 'reason' => 'Chain', 'reverses_movement_id' => $reversal])->assertUnprocessable()->assertJsonPath('errors.reverses_movement_id.0', 'A reversal cannot itself be reversed.');

        $balance = $this->balance($employee, $type, '2026-01-01')->assertOk()->assertJsonPath('confirmed', true)->json('balance');
        $this->assertSame([10.0, 3.5, 1.5, 12.0], [(float) $balance['opening_amount'], (float) $balance['credits'], (float) $balance['debits'], (float) $balance['available']]);
        $this->assertSame($positionId, $this->balance($employee, $type, '2026-12-31')->json('balance.position_id'));
        $this->balance($employee, $type, '2025-12-31')->assertOk()->assertJsonPath('confirmed', false);
        $this->balance($employee, $type, '2027-01-01')->assertOk()->assertJsonPath('confirmed', false);
        $this->movement($positionId, ['amount' => '20', 'direction' => 'debit', 'reason' => 'Synthetic overdraw'])->assertCreated();
        $this->assertSame(-8.0, (float) $this->balance($employee, $type, '2026-06-01')->json('balance.available'));

        $this->assertRefused(fn () => DB::table('leave_position_movements')->where('id', $credit)->update(['amount' => 50]), '23514');
        $this->assertRefused(fn () => DB::table('leave_position_movements')->where('id', $evidence)->delete(), '23514');
        $this->assertRefused(fn () => DB::table('leave_position_movements')->where('id', $credit)->update(['counts_toward_balance' => false]), '23514');
        $this->assertSame(1, AuditEvent::query()->where('subject_id', $credit)->where('reason', 'Synthetic HR adjustment')->count());
    }

    public function test_confirmation_and_balances_stay_inside_the_company_and_need_the_grant(): void
    {
        [$north, $writer, $employee, $type] = $this->setUpCompany('Synthetic Leave North');
        $positionId = $this->recordPosition($employee, $type, '2026-01-01', '2026-12-31', '10')->json('id');
        [$south] = $this->setUpCompany('Synthetic Leave South');
        $this->confirmer($south);

        $this->confirm($positionId)->assertNotFound();
        $this->balance($employee, $type, '2026-06-01')->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->getJson('/api/leave-positions')->assertOk()->assertJsonPath('data', []);

        $flagged = $this->signInFor($north, true, 'active', true);
        $this->confirm($positionId)->assertForbidden();
        $this->balance($employee, $type, '2026-06-01')->assertForbidden();
        $this->getJson('/api/leave-positions')->assertForbidden();

        $northConfirmer = $this->confirmer($north);
        $this->getJson('/api/leave-positions')->assertOk()->assertJsonPath('data.0.id', $positionId);
        $this->postJson('/api/leave-positions', ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'proposed_amount' => '1', 'period_start' => '2027-01-01', 'period_end' => '2027-12-31', 'source_evidence' => 'E', 'stated_basis' => 'B', 'status' => 'proposed'])->assertForbidden();
        $this->movement($positionId, ['amount' => '1', 'direction' => 'credit', 'reason' => 'Confirmer attempt'])->assertForbidden();
        $this->confirm($positionId)->assertOk()->assertJsonPath('confirmation_actor_id', $northConfirmer->id);
        $this->assertTrue((bool) CompanyMembership::query()->where('user_id', $flagged->id)->value('can_manage_employees'));
    }

    public function test_the_grant_command_is_local_audited_and_scoped_to_one_company(): void
    {
        [$company] = $this->setUpCompany('Synthetic Leave Command');
        [$other] = $this->setUpCompany('Synthetic Leave Command Other');
        $user = $this->signInFor($company, false);
        CompanyMembership::query()->create(['user_id' => $user->id, 'company_id' => $other->id, 'status' => 'active']);
        $outsider = User::query()->create(['name' => 'Synthetic Outsider', 'email' => 'outsider-'.strtolower($company->id).'@example.test', 'password' => 'synthetic-passphrase-1']);

        $this->command($user->email, $company->id, 'grant')->expectsOutputToContain('only when APP_ENV is local')->assertFailed();
        $this->app['env'] = 'local';
        $this->command($outsider->email, $company->id, 'grant')->expectsOutputToContain('does not have an active membership')->assertFailed();
        $this->command($user->email, $company->id, 'grant')->assertSuccessful();
        $this->command(strtoupper($user->email), $company->id, 'grant')->expectsOutputToContain('already granted')->assertSuccessful();

        $this->assertTrue(LeaveBalanceConfirmer::query()->where('company_id', $company->id)->where('user_id', $user->id)->exists());
        $this->assertFalse(LeaveBalanceConfirmer::query()->where('company_id', $other->id)->where('user_id', $user->id)->exists());
        $this->assertFalse(LeavePositionWriter::query()->where('user_id', $user->id)->exists());
        $this->command($user->email, $company->id, 'revoke')->assertSuccessful();
        $this->assertFalse(LeaveBalanceConfirmer::query()->where('user_id', $user->id)->exists());
        $this->assertSame(
            [AuditEvent::ACTION_LEAVE_BALANCE_CONFIRMER_GRANTED, AuditEvent::ACTION_LEAVE_BALANCE_CONFIRMER_REVOKED],
            AuditEvent::query()->where('subject_kind', AuditEvent::SUBJECT_LEAVE_BALANCE_CONFIRMER)->where('subject_id', $user->id)->orderBy('acted_at')->orderBy('id')->pluck('action_kind')->all(),
        );
    }

    /**
     * @return array{0: Company, 1: User, 2: Employee, 3: LeaveType}
     */
    private function setUpCompany(string $name): array
    {
        $company = Company::query()->create(['company_name' => $name, 'status' => 'Active']);
        $writer = $this->signInFor($company, false);
        LeavePositionWriter::query()->insert(['company_id' => $company->id, 'user_id' => $writer->id, 'authorized_at' => now()]);
        $type = LeaveType::query()->create(['company_id' => $company->id, 'name' => 'Synthetic Annual', 'status' => 'Active']);

        return [$company, $writer, $this->employee($company, 'LC-1'), $type];
    }

    private function confirmer(Company $company): User
    {
        $user = $this->signInFor($company, false);
        LeaveBalanceConfirmer::query()->insert(['company_id' => $company->id, 'user_id' => $user->id, 'authorized_at' => now()]);

        return $user;
    }

    private function actAs(User $user, Company $company): void
    {
        $this->actingAs($user);
        $this->withSession([CompanyContext::SESSION_KEY => $company->id]);
    }

    private function recordPosition(Employee $employee, LeaveType $type, string $from, string $to, string $amount, string $status = 'proposed'): TestResponse
    {
        return $this->postJson('/api/leave-positions', [
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'proposed_amount' => $amount,
            'period_start' => $from,
            'period_end' => $to,
            'source_evidence' => 'Synthetic HR evidence',
            'stated_basis' => 'Synthetic stated basis',
            'status' => $status,
        ])->assertCreated();
    }

    private function recordAs(User $writer, Company $company, Employee $employee, LeaveType $type): string
    {
        $current = auth()->user();
        $this->actAs($writer, $company);
        $id = $this->recordPosition($employee, $type, '2026-01-01', '2026-12-31', '5')->json('id');
        $this->actAs($current, $company);

        return $id;
    }

    private function confirm(string $positionId): TestResponse
    {
        return $this->postJson('/api/leave-positions/'.$positionId.'/confirm', ['note' => 'Synthetic confirmation']);
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function movement(string $positionId, array $payload): TestResponse
    {
        return $this->postJson('/api/leave-positions/'.$positionId.'/movements', $payload);
    }

    private function balance(Employee $employee, LeaveType $type, string $on): TestResponse
    {
        return $this->getJson('/api/leave-balances?employee_id='.$employee->id.'&leave_type_id='.$type->id.'&on='.$on);
    }

    private function employee(Company $company, string $code): Employee
    {
        return Employee::query()->create(['company_id' => $company->id, 'employee_code' => 'SYN-'.$code, 'display_name' => 'Synthetic '.$code]);
    }

    private function assertRefused(callable $statement, string $sqlState): void
    {
        try {
            DB::transaction($statement);
            $this->fail('The database accepted a refused change.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0]);
        }
    }

    private function command(string $email, string $companyId, string $operation): PendingCommand
    {
        return $this->artisan('hrms:authorize-leave-balance-confirmer', ['--email' => $email, '--company' => $companyId, '--operation' => $operation]);
    }
}
