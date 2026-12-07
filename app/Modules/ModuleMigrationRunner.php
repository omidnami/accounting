<?php

namespace App\Modules;

use App\Models\ModuleSchemaMigration;
use App\Models\ModuleVersion;
use DomainException;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class ModuleMigrationRunner
{
    public function run(ModuleVersion $version): void
    {
        $migrations = (array) ($version->manifest_json['migrations'] ?? []);

        foreach ($migrations as $path) {
            if (! is_string($path) || $path === '') {
                throw new DomainException('MODULE_MIGRATION_PATH_INVALID');
            }

            $fullPath = base_path($path);

            if (! is_file($fullPath)) {
                throw new DomainException("MODULE_MIGRATION_MISSING: {$path}");
            }

            $name = basename($path);
            $checksum = hash_file('sha256', $fullPath);

            if ($checksum === false) {
                throw new DomainException("MODULE_MIGRATION_CHECKSUM_FAILED: {$path}");
            }

            $record = ModuleSchemaMigration::query()
                ->where('module_version_id', $version->id)
                ->where('migration_name', $name)
                ->first();

            if ($record !== null && $record->status === 'applied') {
                if (! hash_equals($record->checksum, $checksum)) {
                    throw new DomainException("MIGRATION_CHECKSUM_MISMATCH: {$name}");
                }

                continue;
            }

            $record ??= new ModuleSchemaMigration([
                'module_version_id' => $version->id,
                'migration_name' => $name,
            ]);
            $record->fill([
                'checksum' => $checksum,
                'status' => 'applying',
                'last_error' => null,
            ])->save();

            try {
                $exitCode = Artisan::call('migrate', [
                    '--path' => $path,
                    '--force' => true,
                ]);

                if ($exitCode !== 0) {
                    throw new DomainException("MIGRATION_FAILED: {$name}");
                }
            } catch (Throwable $exception) {
                $record->forceFill([
                    'status' => 'failed',
                    'last_error' => $exception->getMessage(),
                ])->save();

                throw new DomainException('UPGRADE_FAILED: '.$exception->getMessage(), 0, $exception);
            }

            $record->forceFill([
                'status' => 'applied',
                'applied_at' => now(),
                'last_error' => null,
            ])->save();
        }
    }
}
