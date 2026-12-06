<?php

use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\MenuItemPlacement;
use App\Models\Store;
use App\Models\User;
use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\ModuleLifecycleService;
use App\Modules\NavigationService;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Modules\TestModuleProvider;

function navigationStore(): Store
{
    return Store::query()->where('code', 'MAIN')->firstOrFail();
}

function navigationUser(UserRole $role): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'role' => $role,
        'email_verified_at' => now(),
    ])->save();

    return $user;
}

it('syncs manifest menu items with placements and permissions', function () {
    app(ModuleCatalogSynchronizer::class)->sync();

    $item = MenuItem::query()->where('code', 'pos.quick')->firstOrFail();
    $placement = MenuItemPlacement::query()
        ->where('menu_item_id', $item->id)
        ->firstOrFail();

    expect($item->label)->toBe('صندوق فروش')
        ->and($item->route_name)->toBe('pos.index')
        ->and($item->is_active)->toBeTrue()
        ->and($placement->surface)->toBe('quick_actions')
        ->and($placement->sort_order)->toBe(10)
        ->and($item->permissions()->count())->toBe(1);
});

it('builds permission-aware module navigation for each user', function () {
    app(ModuleCatalogSynchronizer::class)->sync();
    $store = navigationStore();
    $cashier = navigationUser(UserRole::Cashier);
    $warehouse = navigationUser(UserRole::Warehouse);
    $navigation = app(NavigationService::class);

    $cashierMenu = $navigation->forUser($store, $cashier);
    $warehouseMenu = $navigation->forUser($store, $warehouse);

    expect(collect($cashierMenu['quick_actions'])->pluck('code')->all())
        ->toContain('pos.quick')
        ->and(collect($warehouseMenu['quick_actions'])->pluck('code')->all())
        ->not->toContain('pos.quick');
});

it('hides module navigation when the module is disabled', function () {
    app(ModuleCatalogSynchronizer::class)->sync();
    $store = navigationStore();
    $cashier = navigationUser(UserRole::Cashier);

    app(ModuleLifecycleService::class)->disable($store, 'pos', $cashier);

    expect(app(NavigationService::class)->forUser($store, $cashier)['quick_actions'])
        ->toBe([]);
});

it('accepts sidebar contributions from a module manifest without frontend changes', function () {
    app(StoreSeeder::class)->run();
    config()->set('modules.enabled', ['pos', 'c12_test']);
    config()->set('modules.catalog.c12_test', [
        'label' => 'ماژول منوی آزمایشی',
        'version' => '1.0.0',
        'profiles' => [],
        'provider' => TestModuleProvider::class,
        'is_core' => false,
        'dependencies' => [['code' => 'core', 'constraint' => '^1.0']],
        'permissions' => [],
        'ui' => [],
        'menu_items' => [[
            'code' => 'c12.sidebar',
            'label' => 'منوی آزمایشی',
            'surface' => 'sidebar',
            'route' => 'dashboard',
            'icon' => 'layout-grid',
            'sort_order' => 5,
            'permissions' => [],
        ]],
        'migrations' => [],
        'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
        'settings_schema' => [],
    ]);

    app(ModuleCatalogSynchronizer::class)->sync();
    $store = navigationStore();
    $manager = navigationUser(UserRole::Manager);
    $menu = app(NavigationService::class)->forUser($store, $manager);

    expect(collect($menu['sidebar'])->pluck('code')->all())->toContain('c12.sidebar');
});

it('shares module navigation with inertia', function () {
    app(ModuleCatalogSynchronizer::class)->sync();
    $cashier = navigationUser(UserRole::Cashier);

    $this->actingAs($cashier)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('module_navigation.quick_actions')
            ->where('module_navigation.quick_actions', fn ($items): bool => collect($items)->contains(
                fn (array $item): bool => $item['code'] === 'pos.quick',
            )));
});
