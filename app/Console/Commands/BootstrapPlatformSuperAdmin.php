<?php

namespace App\Console\Commands;

use App\Audit\ConsoleProvenance;
use App\Models\PlatformAdministrator;
use App\Models\PlatformAuditEvent;
use App\Models\User;
use App\Platform\PlatformPermission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * M3-A (PLATFORM-AUTH-01): appoint the FIRST Super Admin. Guarded and audited.
 *
 * - Local only (APP_ENV=local); the target database must be confirmed with --database
 *   and be the isolated test database or the local UAT database (never production).
 * - Refuses while any active Super Admin exists: later appointments are made by a
 *   Super Admin through the audited platform service, never from the console.
 * - Promotes an EXISTING user only; it creates no user, password, company, membership
 *   or company grant, and grants no company access (D2).
 * - Writes one append-only platform audit event in the same transaction.
 */
class BootstrapPlatformSuperAdmin extends Command
{
    public const ALLOWED_DATABASES = ['proedge_new_hrms_test', 'proedge_new_hrms_uat'];

    protected $signature = 'hrms:platform-bootstrap-super-admin
        {--email= : Exact email of an existing user}
        {--reason= : Required reason (recorded in the platform audit)}
        {--database= : Required confirmation of the connected database}';

    protected $description = 'Appoint the first platform Super Admin from an existing user. Local only, audited; refused once an active Super Admin exists.';

    public function handle(): int
    {
        if (! $this->laravel->environment('local')) {
            $this->error('This command runs only when APP_ENV is local. Nothing was changed.');

            return self::FAILURE;
        }
        $confirmation = (string) $this->option('database');
        $connected = (string) DB::selectOne('select current_database() as name')->name;
        if (! in_array($confirmation, self::ALLOWED_DATABASES, true) || $confirmation !== $connected) {
            $this->error('Confirm the connected database with --database (allowed: '.implode(', ', self::ALLOWED_DATABASES).'). Nothing was changed.');

            return self::FAILURE;
        }
        $email = trim((string) $this->option('email'));
        $reason = trim((string) $this->option('reason'));
        if ($email === '' || $reason === '' || mb_strlen($reason) > 1000) {
            $this->error('An existing user email and a reason (at most 1000 characters) are required. Nothing was changed.');

            return self::FAILURE;
        }

        $result = DB::transaction(function () use ($email, $reason): string {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('platform_administrators.super_admin'))");
            if (PlatformAdministrator::query()->where('tier', PlatformPermission::TIER_SUPER_ADMIN)->where('status', PlatformAdministrator::STATUS_ACTIVE)->exists()) {
                return 'exists';
            }
            $users = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->limit(2)->get();
            if ($users->count() !== 1) {
                return 'no_user';
            }
            $user = $users->first();
            if (PlatformAdministrator::query()->where('user_id', $user->id)->exists()) {
                return 'already_platform';
            }
            $administrator = PlatformAdministrator::query()->create([
                'user_id' => $user->id,
                'tier' => PlatformPermission::TIER_SUPER_ADMIN,
                'status' => PlatformAdministrator::STATUS_ACTIVE,
                'appointed_by_user_id' => null,
            ]);
            PlatformAuditEvent::query()->create([
                'acting_user_id' => null,
                'action_kind' => PlatformAuditEvent::ACTION_SUPER_ADMIN_BOOTSTRAPPED,
                'subject_kind' => PlatformAuditEvent::SUBJECT_PLATFORM_ADMINISTRATOR,
                'subject_id' => (string) $administrator->id,
                'company_id' => null,
                'previous_value' => null,
                'new_value' => ['user_id' => (string) $user->id, 'tier' => PlatformPermission::TIER_SUPER_ADMIN, 'status' => PlatformAdministrator::STATUS_ACTIVE]
                    + ConsoleProvenance::context('hrms:platform-bootstrap-super-admin'),
                'reason' => $reason,
                'source' => 'console',
                'acted_at' => now(),
            ]);

            return 'created';
        });

        return match ($result) {
            'created' => $this->done(),
            'exists' => $this->refuse('An active Super Admin already exists. Further appointments are made by a Super Admin through the audited platform service. Nothing was changed.'),
            'no_user' => $this->refuse('No single existing user has that email. This command never creates users. Nothing was changed.'),
            default => $this->refuse('That user already has a platform administrator record. Nothing was changed.'),
        };
    }

    private function done(): int
    {
        $this->info('First Super Admin appointed and audited. No company access was granted.');

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
