<?php

namespace App\Modules;

use App\Models\ModuleSchemaMigration;
use App\Models\ModuleVersion;
use DomainException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ModuleMigrationRunner
{
    public function run(ModuleVersion $version): void
    {
        $lock = Cache::lock($this->lockKey(), 600);

        if (! $lock->get()) {
            throw new DomainException('MIGRATION_LOCK_UNAVAILABLE');
        }

        try {
            $this->runMigrations($version);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<int, string>
     */
    public function rollback(ModuleVersion $version): array
    {
        $lock = Cache::lock($this->lockKey(), 600);

        if (! $lock->get()) {
            throw new DomainException('MIGRATION_LOCK_UNAVAILABLE');
        }

        try {
            return $this->rollbackMigrations($version);
        } finally {
            $lock->release();
        }
    }

    public function lockKey(): string
    {
        $database = (string) config('database.connections.'.config('database.default').'.database', 'default');

        return 'accounting:module-migrations:'.sha1($database);
    }

    private function runMigrations(ModuleVersion $version): void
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
                'rolled_back_at' => null,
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
                'rolled_back_at' => null,
                'last_error' => null,
            ])->save();
        }
    }

    /**
     * @return array<int, string>
     */
    private function rollbackMigrations(ModuleVersion $version): array
    {
        $paths = collect((array) ($version->manifest_json['migrations'] ?? []))
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->mapWithKeys(fn (string $path): array => [basename($path) => $path]);
        $records = ModuleSchemaMigration::query()
            ->where('module_version_id', $version->id)
            ->where('status', 'applied')
            ->orderByDesc('id')
            ->get();
        $rolledBack = [];

        foreach ($records as $record) {
            $path = $paths->get($record->migration_name);

            if (! is_string($path) || ! is_file(base_path($path))) {
                throw new DomainException("MODULE_MIGRATION_MISSING: {$record->migration_name}");
            }

            $exitCode = Artisan::call('migrate:rollback', [
                '--path' => $path,
                '--force' => true,
            ]);

            if ($exitCode !== 0) {
                throw new DomainException("MIGRATION_ROLLBACK_FAILED: {$record->migration_name}");
            }

            $record->forceFill([
                'status' => 'rolled_back',
                'rolled_back_at' => now(),
                'last_error' => null,
            ])->save();
            $rolledBack[] = $record->migration_name;
        }

        return $rolledBack;
    }
}
