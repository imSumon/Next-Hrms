<?php

namespace App\Console\Commands;

use App\Uat\UatFixtureSeeder;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * UAT-01C: preview, then optionally apply, the garments UAT fixture to UAT-ATL
 * in the local test database. Preview is the default and writes nothing.
 */
class SeedUatData extends Command
{
    protected $signature = 'hrms:uat-seed-data
        {--database= : Required confirmation of the target: proedge_new_hrms_test}
        {--company= : Required: UAT-ATL}
        {--manifest= : Fixture manifest path, default database/uat/atl_garments_v1.php}
        {--operator= : Name of the person applying the fixture}
        {--reason= : Why the fixture is applied}
        {--apply : Write the missing records; without it nothing is written}';

    protected $description = 'Preview, then optionally apply, the UAT-ATL garments fixture in proedge_new_hrms_test only. Existing identical records are kept; conflicts refuse the whole apply; nothing outside UAT-ATL is changed.';

    public function handle(UatFixtureSeeder $seeder): int
    {
        try {
            $database = $seeder->assertTarget($this->option('database'));
            $company = $seeder->company($this->option('company'));
            $manifest = $seeder->loadManifest($this->manifestPath());
            $plan = $seeder->plan($manifest, $company);
            $this->line('Target database: '.$database.'; company: '.$company->getAttribute('company_code').' '.$company->company_name);
            $this->table(['Section', 'Create', 'Existing', 'Conflict'], array_map(fn (string $section, array $counts): array => [$section, $counts['create'], $counts['exists'], $counts['conflict']], array_keys($plan['sections']), $plan['sections']));
            foreach (array_slice($plan['conflicts'], 0, 10) as $conflict) {
                $this->warn('Conflict: '.$conflict);
            }
            $creates = array_sum(array_column($plan['sections'], 'create'));
            if (! $this->option('apply')) {
                $this->info('Preview only. Nothing was written. '.$creates.' records would be created; '.count($plan['conflicts']).' conflict(s).');

                return $plan['conflicts'] === [] ? self::SUCCESS : self::FAILURE;
            }
            $result = $seeder->apply($manifest, $company, (string) $this->option('operator'), (string) $this->option('reason'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (ValidationException $exception) {
            $this->error('A domain service refused a fixture record; nothing was written: '.implode(' ', $exception->validator->errors()->all()));

            return self::FAILURE;
        }
        if ($result['created'] === 0) {
            $this->info('Everything in the fixture already exists. Nothing was written.');

            return self::SUCCESS;
        }
        $this->info($result['created'].' UAT fixture records were created; '.$result['existing'].' already existed.');

        return self::SUCCESS;
    }

    private function manifestPath(): string
    {
        $path = (string) ($this->option('manifest') ?: 'database/uat/atl_garments_v1.php');

        return preg_match('/^([A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) ? $path : base_path($path);
    }
}
