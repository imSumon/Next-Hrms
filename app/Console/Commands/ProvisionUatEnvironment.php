<?php

namespace App\Console\Commands;

use App\Uat\UatProvisioner;
use Illuminate\Console\Command;
use RuntimeException;

class ProvisionUatEnvironment extends Command
{
    protected $signature = 'hrms:uat-provision
        {--manifest= : UAT manifest path, default database/uat/phase1.php}
        {--operator= : Name of the person applying the manifest}
        {--reason= : Why the manifest is applied}
        {--credentials-dir= : Directory outside the repository for generated credentials}
        {--apply : Write the planned records; without it nothing is written}';

    protected $description = 'Preview, then optionally apply, the Phase 1 UAT companies, users, memberships and scoped grants. Local only, UAT companies only, audited. Passwords are generated and written to a restricted file, never shown.';

    public function handle(UatProvisioner $provisioner): int
    {
        try {
            $database = $provisioner->assertTarget();
            $manifest = $provisioner->loadManifest($this->manifestPath());
            $steps = $provisioner->plan($manifest);
            $this->line('Target database: '.$database);
            $this->table(['Step', 'Record', 'Company', 'State'], array_map(fn (array $step): array => [$step['step'], $step['record'], $step['company'], $step['state']], $steps));
            if (! $this->option('apply')) {
                $this->info('Preview only. Nothing was written. '.count(array_filter($steps, fn (array $step): bool => $step['state'] === 'create')).' records would be created. Re-run with --apply, --operator and --reason to write them.');

                return self::SUCCESS;
            }
            $result = $provisioner->apply($manifest, (string) $this->option('operator'), (string) $this->option('reason'), (string) ($this->option('credentials-dir') ?: $provisioner->defaultCredentialsDirectory()));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if ($result['created'] === 0) {
            $this->info('Everything in the manifest already exists. Nothing was written.');

            return self::SUCCESS;
        }
        $this->info($result['created'].' UAT records were created; '.$result['existing'].' already existed.');
        if ($result['credentials_file'] !== null) {
            $this->info('Credentials for new users were written to '.$result['credentials_file'].'. Share them privately; they are not shown here.');
        }

        return self::SUCCESS;
    }

    private function manifestPath(): string
    {
        $path = (string) ($this->option('manifest') ?: 'database/uat/phase1.php');

        return preg_match('/^([A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) ? $path : base_path($path);
    }
}
