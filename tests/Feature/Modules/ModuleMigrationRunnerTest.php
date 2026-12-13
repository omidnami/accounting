<?php

use App\Models\Module;
use App\Models\ModuleSchemaMigration;
use App\Models\ModuleVersion;
use App\Modules\ModuleMigrationRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

it('locks, applies and rolls back module migrations with a recorded run', function () {
    $path = 'tests/Fixtures/module_migrations/2026_12_14_999999_create_module_runner_test_table.php';
    $manifest = ['migrations' => [$path]];
    $module = Module::query()->create([
        'code' => 'runner-test',
        'label' => 'Runner Test',
        'is_core' => false,
        'is_active' => true,
    ]);
    $version = ModuleVersion::query()->create([
        'module_id' => $module->id,
        'version' => '1.0.0',
        'manifest_json' => $manifest,
        'manifest_hash' => hash('sha256', (string) json_encode($manifest)),
    ]);
    $runner = app(ModuleMigrationRunner::class);
    $lock = Cache::lock($runner->lockKey(), 60);

    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $runner->run($version))
            ->toThrow(DomainException::class, 'MIGRATION_LOCK_UNAVAILABLE');
    } finally {
        $lock->release();
    }

    $runner->run($version);

    expect(Schema::hasTable('module_runner_test_table'))->toBeTrue()
        ->and(ModuleSchemaMigration::query()
            ->where('module_version_id', $version->id)
            ->where('status', 'applied')
            ->exists())->toBeTrue();

    $rolledBack = $runner->rollback($version);

    expect($rolledBack)->toHaveCount(1)
        ->and(Schema::hasTable('module_runner_test_table'))->toBeFalse()
        ->and(ModuleSchemaMigration::query()
            ->where('module_version_id', $version->id)
            ->where('status', 'rolled_back')
            ->whereNotNull('rolled_back_at')
            ->exists())->toBeTrue();
});
