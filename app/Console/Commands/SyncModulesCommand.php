<?php

namespace App\Console\Commands;

use App\Modules\ModuleCatalogSynchronizer;
use Illuminate\Console\Command;

class SyncModulesCommand extends Command
{
    protected $signature = 'modules:sync
        {--module= : Sync only one module code}
        {--dry-run : Report changes without writing}';

    protected $description = 'Sync the deployment module catalog into the database.';

    public function handle(ModuleCatalogSynchronizer $synchronizer): int
    {
        $module = $this->option('module');
        $dryRun = (bool) $this->option('dry-run');

        try {
            $result = $synchronizer->sync(
                is_string($module) && $module !== '' ? $module : null,
                $dryRun,
            );
        } catch (\Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(
            ($dryRun ? 'Dry-run: ' : '').count($result['synced']).' module(s) would be synced.',
        );

        foreach ($result['synced'] as $code) {
            $this->line("  + {$code}");
        }

        foreach ($result['unchanged'] as $code) {
            $this->line("  = {$code}");
        }

        foreach ($result['deactivated'] as $code) {
            $this->line("  - {$code} (deactivated)");
        }

        return self::SUCCESS;
    }
}
