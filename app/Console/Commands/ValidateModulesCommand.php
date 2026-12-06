<?php

namespace App\Console\Commands;

use App\Modules\ModuleRegistry;
use Illuminate\Console\Command;
use Throwable;

class ValidateModulesCommand extends Command
{
    protected $signature = 'modules:validate {--module= : Validate only one module code}';

    protected $description = 'Validate module manifests, providers and dependencies.';

    public function handle(ModuleRegistry $registry): int
    {
        $option = $this->option('module');
        $module = is_string($option) && $option !== '' ? $option : null;

        try {
            $manifests = $module !== null
                ? [$registry->get($module)]
                : $registry->all();
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($manifests as $manifest) {
            $this->line(sprintf(
                '  ✓ %s@%s (%s)',
                $manifest->name,
                $manifest->version,
                $manifest->provider ?? 'no provider',
            ));
        }

        $this->components->info(count($manifests).' module manifest(s) are valid.');

        return self::SUCCESS;
    }
}
