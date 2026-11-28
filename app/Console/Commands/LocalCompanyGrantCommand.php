<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Shared checks for local-only, audited company-scoped leave commands.
 */
abstract class LocalCompanyGrantCommand extends Command
{
    protected function localOnly(): bool
    {
        if (! $this->laravel->environment('local')) {
            $this->error('This command runs only when APP_ENV is local.');

            return false;
        }

        return true;
    }

    protected function activeCompany(string $companyId): ?Company
    {
        $company = Company::query()->find($companyId);
        if (! $company instanceof Company || $company->status !== 'Active') {
            $this->error('That company does not exist or is not active. This command does not create companies.');

            return null;
        }

        return $company;
    }

    protected function memberUser(string $email, Company $company, bool $requireMembership): ?User
    {
        $users = User::query()->whereRaw('lower(email) = lower(?)', [$email])->get();
        if ($users->count() !== 1) {
            $this->error($users->isEmpty() ? 'That user does not exist. This command does not create users.' : 'More than one user matches that email. Nothing was changed.');

            return null;
        }
        $user = $users->first();
        if ($requireMembership && ! CompanyMembership::query()->where('user_id', $user->id)->where('company_id', $company->id)->where('status', 'active')->exists()) {
            $this->error('That user does not have an active membership in that company. Nothing was changed.');

            return null;
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $new
     */
    protected function auditGrant(Company $company, string $subjectKind, string $subjectId, string $action, array $previous, array $new): void
    {
        AuditEvent::query()->create([
            'company_id' => $company->id,
            'subject_kind' => $subjectKind,
            'subject_id' => $subjectId,
            'action_kind' => $action,
            'acting_user_id' => null,
            'acted_at' => now(),
            'previous_value' => $previous,
            'new_value' => $new,
            'reason' => 'Console command '.$this->getName(),
        ]);
    }
}
