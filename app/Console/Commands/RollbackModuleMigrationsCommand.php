<?php

namespace App\Console\Commands;

use App\Models\Module;
use App\Models\ModuleVersion;
use App\Modules\ModuleMigrationRunner;
use Illuminate\Console\Command;

class RollbackModuleMigrationsCommand extends Command
{
    protected $signature = 'modules:migrate:rollback
        {module : Module code}
        {--version= : Module version; defaults to current/latest}
        {--force : Confirm destructive rollback}';

    protected $description = 'Roll back applied migrations for a module version under the deployment lock';

    public function handle(ModuleMigrationRunner $migrations): int
    {
        if (! $this->option('force')) {
            $this->error('--force is required for module migration rollback.');

            return self::FAILURE;
        }

        $moduleCode = $this->argument('module');
        $module = Module::query()
            ->where('code', is_string($moduleCode) ? $moduleCode : '')
            ->first();

        if ($module === null) {
            $this->error('Module not found.');

            return self::FAILURE;
        }

        $versionOption = $this->option('version');
        $version = is_string($versionOption) && $versionOption !== ''
            ? ModuleVersion::query()
                ->where('module_id', $module->id)
                ->where('version', $versionOption)
                ->first()
            : ($module->currentVersion
                ?? ModuleVersion::query()->where('module_id', $module->id)->latest('id')->first());

        if ($version === null) {
            $this->error('Module version not found.');

            return self::FAILURE;
        }

        $rolledBack = $migrations->rollback($version);

        if ($rolledBack === []) {
            $this->info('No applied module migrations to roll back.');

            return self::SUCCESS;
        }

        $this->table(['Rolled back migration'], array_map(fn (string $name): array => [$name], $rolledBack));
        $this->info('Module migration rollback completed.');

        return self::SUCCESS;
    }
}
