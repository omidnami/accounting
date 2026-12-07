<?php

use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\ModuleLifecycleEvent;
use App\Models\ModuleSchemaMigration;
use App\Models\ModuleVersion;
use App\Models\Store;
use App\Models\StoreModule;
use App\Models\User;
use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\ModuleLifecycleService;
use App\Modules\ModuleManager;
use App\Modules\PermissionSynchronizer;
use App\Modules\Pos\Contracts\PosShiftInspector;
use App\Modules\Pos\Services\DatabasePosShiftInspector;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Modules\TestModuleProvider;

function moduleStore(): Store
{
    return Store::query()->where('code', 'MAIN')->firstOrFail();
}

function moduleManagerUser(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();

    return $user;
}

it('syncs deployment manifests into the module catalog idempotently', function () {
    $synchronizer = app(ModuleCatalogSynchronizer::class);
    $first = $synchronizer->sync();
    $second = $synchronizer->sync();

    expect($first['synced'])->toContain('core', 'pos')
        ->and($second['synced'])->toBe([])
        ->and($second['unchanged'])->toContain('core', 'pos')
        ->and(Module::query()->where('code', 'pos')->firstOrFail()->is_active)->toBeTrue()
        ->and(ModuleVersion::query()
            ->whereHas('module', fn ($query) => $query->where('code', 'pos'))
            ->where('version', '1.2.0')
            ->exists())->toBeTrue()
        ->and(app(PosShiftInspector::class))->toBeInstanceOf(DatabasePosShiftInspector::class);
});

it('installs and enables a module with lifecycle state events and audit', function () {
    $store = moduleStore();
    $manager = moduleManagerUser();
    $lifecycle = app(ModuleLifecycleService::class);

    $lifecycle->enable($store, 'pos', $manager);

    $row = StoreModule::query()
        ->where('store_id', $store->id)
        ->where('module', 'pos')
        ->firstOrFail();

    expect($row->status)->toBe(ModuleStatus::Enabled)
        ->and($row->enabled)->toBeTrue()
        ->and($row->installed_at)->not->toBeNull()
        ->and($row->enabled_at)->not->toBeNull()
        ->and(ModuleLifecycleEvent::query()->where('event', 'module.enabled')->exists())->toBeTrue()
        ->and(AuditLog::query()
            ->where('auditable_type', $store->getMorphClass())
            ->where('auditable_id', $store->id)
            ->where('event', 'module_enabled')
            ->exists())->toBeTrue();

    $lifecycle->disable($store, 'pos', $manager);

    expect($row->refresh()->status)->toBe(ModuleStatus::Disabled)
        ->and($row->enabled)->toBeFalse()
        ->and(ModuleLifecycleEvent::query()->where('event', 'module.disabled')->exists())->toBeTrue();
});

it('blocks pos routes and ui contributions when the module is disabled', function () {
    $store = moduleStore();
    $manager = moduleManagerUser();
    $lifecycle = app(ModuleLifecycleService::class);
    app(ModuleCatalogSynchronizer::class)->sync();
    app(PermissionSynchronizer::class)->seedSystemRoles();

    $this->actingAs($manager)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('enabled_modules', fn ($modules): bool => collect($modules)->contains('pos'))
            ->where('module_ui', fn ($items): bool => collect($items)->contains(
                fn (array $item): bool => $item['module'] === 'pos',
            )));

    $lifecycle->disable($store, 'pos', $manager);

    $this->actingAs($manager)
        ->get(route('pos.index'))
        ->assertForbidden();

    $this->actingAs($manager)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('enabled_modules', fn ($modules): bool => ! collect($modules)->contains('pos'))
            ->where('module_ui', fn ($items): bool => collect($items)->every(
                fn (array $item): bool => $item['module'] !== 'pos',
            )));
});

it('never disables the core module', function () {
    $store = moduleStore();

    expect(fn () => app(ModuleLifecycleService::class)->disable($store, 'core'))
        ->toThrow(DomainException::class);
});

it('exposes module settings to managers', function () {
    $manager = moduleManagerUser();

    $this->actingAs($manager)
        ->get(route('module-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Modules')
            ->has('modules'));
});

it('rejects unknown modules from the catalog', function () {
    expect(fn () => app(ModuleManager::class)->enabled('tenant-uploaded-zip', moduleStore()))
        ->toThrow(InvalidArgumentException::class, 'Unknown module');
});

it('runs module migrations once and records schema checkpoints', function () {
    config()->set('modules.catalog.c10_test', [
        'label' => 'ماژول آزمایشی C10',
        'version' => '1.0.0',
        'profiles' => ['test'],
        'provider' => TestModuleProvider::class,
        'is_core' => false,
        'dependencies' => [['code' => 'core', 'constraint' => '^1.0']],
        'permissions' => [],
        'ui' => [],
        'migrations' => ['tests/Fixtures/Modules/2026_12_06_900001_create_c10_test_module_table.php'],
        'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
        'settings_schema' => [],
    ]);

    $store = moduleStore();
    $lifecycle = app(ModuleLifecycleService::class);

    $lifecycle->install($store, 'c10_test');
    $lifecycle->install($store, 'c10_test');

    $row = StoreModule::query()
        ->where('store_id', $store->id)
        ->where('module', 'c10_test')
        ->firstOrFail();

    expect(Schema::hasTable('c10_test_module_items'))->toBeTrue()
        ->and($row->status)->toBe(ModuleStatus::Installed)
        ->and(ModuleSchemaMigration::query()
            ->where('migration_name', '2026_12_06_900001_create_c10_test_module_table.php')
            ->where('status', 'applied')
            ->count())->toBe(1);
});
