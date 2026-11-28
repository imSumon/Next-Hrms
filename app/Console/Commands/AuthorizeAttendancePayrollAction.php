<?php

namespace App\Console\Commands;

use App\Audit\ConsoleProvenance;
use App\Console\LocalTestDatabaseGuard;
use App\Models\AttendancePayrollActionGrant;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuthorizeAttendancePayrollAction extends Command
{
    protected $signature = 'hrms:authorize-attendance-payroll-action
        {--email= : Existing user email}
        {--company= : Existing company id}
        {--action= : finalize_attendance_period, reopen_attendance_period, handoff_attendance_period, review_missing_punch, consume_attendance_handoff, manage_attendance_setup, manage_roster, resolve_attendance_leave_conflict, or approve_initial_employment_facts}
        {--revoke : Remove that one grant}
        {--database= : Required confirmation of the target: proedge_new_hrms_test}';

    protected $description = 'Grant or revoke one company-scoped attendance period, missing-punch review, payroll intake, attendance setup, or roster action. This is not a role hierarchy.';

    public function handle(): int
    {
        if (! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This command runs only when APP_ENV is local or testing.');

            return self::FAILURE;
        }
        $refusal = LocalTestDatabaseGuard::adminRefusal($this->option('database'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        $companyId = trim((string) $this->option('company'));
        $action = trim((string) $this->option('action'));
        if ($email === '' || $companyId === '' || ! in_array($action, AttendancePayrollActionGrant::ACTIONS, true)) {
            $this->error('Email, company id, and a known action are required.');

            return self::FAILURE;
        }
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $company = Company::query()->find($companyId);
        if ($user === null || $company === null) {
            $this->error('That user or company does not exist. This command does not create either.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            DB::transaction(function () use ($user, $company, $action): void {
                $removed = AttendancePayrollActionGrant::query()
                    ->where('user_id', $user->id)
                    ->where('company_id', $company->id)
                    ->where('action_key', $action)
                    ->delete();
                if ($removed > 0) {
                    $this->audit($company->id, $user->id, $action, false);
                }
            });
            $this->info('Grant '.$action.' removed for '.$user->email.' in '.$company->company_name.'. No other company was changed.');

            return self::SUCCESS;
        }

        $member = CompanyMembership::query()
            ->where('user_id', $user->id)
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->exists();
        if (! $member) {
            $this->error('That user does not have an active membership in that company. This command does not create memberships.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $company, $action): void {
            $existed = AttendancePayrollActionGrant::query()
                ->where('user_id', $user->id)
                ->where('company_id', $company->id)
                ->where('action_key', $action)
                ->lockForUpdate()
                ->exists();
            AttendancePayrollActionGrant::query()->updateOrInsert(
                ['user_id' => $user->id, 'company_id' => $company->id, 'action_key' => $action],
                ['authorized_at' => now()],
            );
            // Audited only when the grant is new; repeating a grant changes no permission.
            if (! $existed) {
                $this->audit($company->id, $user->id, $action, true);
            }
        });
        $this->info('Grant '.$action.' stored for '.$user->email.' in '.$company->company_name.'. No other company was changed.');

        return self::SUCCESS;
    }

    /**
     * The console has no authenticated operator, so no acting user is claimed;
     * only unverified console provenance is recorded.
     */
    private function audit(string $companyId, string $userId, string $action, bool $granted): void
    {
        AuditEvent::query()->create([
            'company_id' => $companyId,
            'subject_kind' => AuditEvent::SUBJECT_ATTENDANCE_PAYROLL_ACTION_GRANT,
            'subject_id' => $userId,
            'action_kind' => $granted ? AuditEvent::ACTION_ATTENDANCE_PAYROLL_ACTION_GRANTED : AuditEvent::ACTION_ATTENDANCE_PAYROLL_ACTION_REVOKED,
            'acting_user_id' => null,
            'acted_at' => now(),
            'previous_value' => ['granted' => ! $granted],
            'new_value' => [
                'user_id' => $userId,
                'company_id' => $companyId,
                'action_key' => $action,
                'operation' => $granted ? 'grant' : 'revoke',
                'granted' => $granted,
            ] + ConsoleProvenance::context('hrms:authorize-attendance-payroll-action'),
            'reason' => 'Console command hrms:authorize-attendance-payroll-action',
        ]);
    }
}
