<?php

namespace App\Console\Commands;

use App\Uat\UatProvisioner;
use Illuminate\Console\Command;
use RuntimeException;

class SetUatAttendancePolicyFields extends Command
{
    protected $signature = 'hrms:uat-attendance-policy-fields
        {--company= : UAT company code, UAT-ATL or UAT-ISO}
        {--manifest= : UAT manifest path, default database/uat/phase1.php}
        {--operator= : Name of the person applying the change}
        {--reason= : Why the change is applied}
        {--apply : Write the change; without it nothing is written}';

    protected $description = 'Preview, then optionally set, the weekly-off status codes, status correction and missing-punch request settings of a UAT company attendance policy from the manifest. Local only, UAT companies only, audited.';

    public function handle(UatProvisioner $provisioner): int
    {
        $code = (string) $this->option('company');
        try {
            $provisioner->assertTarget();
            $manifest = $provisioner->loadManifest($this->manifestPath());
            $plan = $provisioner->policyPlan($manifest, $code);
            $rows = array_map(fn (string $field, array $change): array => [$field, var_export($change['from'], true), var_export($change['to'], true)], array_keys($plan['changes']), $plan['changes']);
            if ($rows === []) {
                $this->info('The attendance policy of '.$code.' already matches the manifest. Nothing was written.');

                return self::SUCCESS;
            }
            $this->table(['Field', 'Current', 'Manifest'], $rows);
            if (! $this->option('apply')) {
                $this->info('Preview only. Nothing was written. Re-run with --apply, --operator and --reason to set these fields.');

                return self::SUCCESS;
            }
            $changes = $provisioner->applyPolicyFields($manifest, $code, (string) $this->option('operator'), (string) $this->option('reason'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info(count($changes).' attendance policy fields of '.$code.' were set.');

        return self::SUCCESS;
    }

    private function manifestPath(): string
    {
        $path = (string) ($this->option('manifest') ?: 'database/uat/phase1.php');

        return preg_match('/^([A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) ? $path : base_path($path);
    }
}
