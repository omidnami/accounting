<?php

use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\MenuItemPlacement;
use App\Models\Module;
use App\Models\Permission;
use App\Models\Store;
use App\Models\User;
use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\ModuleLifecycleService;
use App\Modules\NavigationService;
use App\Modules\NavigationStateService;
use App\Modules\PermissionSynchronizer;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Modules\TestModuleProvider;

function syncNavigationCatalog(): void
{
    app(ModuleCatalogSynchronizer::class)->sync();
    app(PermissionSynchronizer::class)->seedSystemRoles();
}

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
    syncNavigationCatalog();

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
    syncNavigationCatalog();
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
    syncNavigationCatalog();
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

    syncNavigationCatalog();
    $store = navigationStore();
    $manager = navigationUser(UserRole::Manager);
    $menu = app(NavigationService::class)->forUser($store, $manager);

    expect(collect($menu['sidebar'])->pluck('code')->all())->toContain('c12.sidebar');
});

it('shares module navigation with inertia', function () {
    syncNavigationCatalog();
    $cashier = navigationUser(UserRole::Cashier);

    $this->actingAs($cashier)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('module_navigation.quick_actions')
            ->where('module_navigation.quick_actions', fn ($items): bool => collect($items)->contains(
                fn (array $item): bool => $item['code'] === 'pos.quick',
            )));
});

it('drops a child when its parent is hidden by permissions', function () {
    syncNavigationCatalog();
    $store = navigationStore();
    $cashier = navigationUser(UserRole::Cashier);
    $parent = MenuItem::query()->create([
        'code' => 'c12.hidden.parent',
        'label' => 'والد مخفی',
        'type' => 'item',
        'route_name' => 'dashboard',
        'is_active' => true,
        'permission_logic' => 'any',
    ]);
    MenuItemPlacement::query()->create([
        'menu_item_id' => $parent->id,
        'surface' => 'sidebar',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $permission = Permission::query()->where('code', 'core.modules.lifecycle.manage')->firstOrFail();
    $parent->permissions()->create(['permission_id' => $permission->id]);

    $child = MenuItem::query()->create([
        'code' => 'c12.hidden.child',
        'label' => 'فرزند مخفی',
        'type' => 'item',
        'route_name' => 'dashboard',
        'is_active' => true,
        'permission_logic' => 'any',
    ]);
    MenuItemPlacement::query()->create([
        'menu_item_id' => $child->id,
        'surface' => 'sidebar',
        'parent_menu_item_id' => $parent->id,
        'sort_order' => 1,
        'is_active' => true,
    ]);

    $menu = app(NavigationService::class)->forUser($store, $cashier);

    expect(collect($menu['sidebar'])->pluck('code')->all())
        ->not->toContain('c12.hidden.parent')
        ->not->toContain('c12.hidden.child');
});

it('rejects menu items that reference unknown permissions', function () {
    config()->set('modules.catalog.c12_bad_menu', [
        'label' => 'ماژول منوی خراب',
        'version' => '1.0.0',
        'profiles' => [],
        'provider' => TestModuleProvider::class,
        'is_core' => false,
        'dependencies' => [['code' => 'core', 'constraint' => '^1.0']],
        'permissions' => [],
        'ui' => [],
        'menu_items' => [[
            'code' => 'c12.bad.permission',
            'label' => 'منوی خراب',
            'surface' => 'sidebar',
            'route' => 'dashboard',
            'permissions' => ['missing.permission'],
        ]],
        'migrations' => [],
        'events' => ['listeners' => [], 'jobs' => [], 'schedules' => []],
        'settings_schema' => [],
    ]);

    expect(fn () => app(ModuleCatalogSynchronizer::class)->sync())
        ->toThrow(DomainException::class, 'MENU_PERMISSION_UNKNOWN');
});

it('bootstraps modules permissions and navigation through the database seeder', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Module::query()->where('code', 'pos')->exists())->toBeTrue()
        ->and(Permission::query()->where('code', 'pos.session.open')->exists())->toBeTrue()
        ->and(MenuItem::query()->where('code', 'pos.quick')->exists())->toBeTrue();
});

it('tracks navigation versions and bumps module state on lifecycle changes', function () {
    syncNavigationCatalog();
    $store = navigationStore();
    $manager = navigationUser(UserRole::Manager);
    $state = app(NavigationStateService::class);

    $before = $state->versions($store);

    expect($before['menu_version'])->toBeGreaterThan(0)
        ->and($before['permission_version'])->toBeGreaterThan(0);

    app(ModuleLifecycleService::class)->disable($store, 'pos', $manager);

    $after = $state->versions($store);

    expect($after['module_state_version'])->toBeGreaterThan($before['module_state_version']);
});

it('nests child menu items under their parent and never renders them at the sidebar root', function () {
    syncNavigationCatalog();
    $store = navigationStore();
    $manager = navigationUser(UserRole::Manager);
    $sidebar = collect(app(NavigationService::class)->forUser($store, $manager)['sidebar']);
    $inventory = $sidebar->firstWhere('code', 'core.inventory');

    expect($sidebar->pluck('code')->all())
        ->not->toContain('core.inventory.products')
        ->not->toContain('core.inventory.warehouses')
        ->and($sidebar->pluck('id')->duplicates()->isEmpty())->toBeTrue()
        ->and(collect($inventory['children'] ?? [])->pluck('code')->all())
        ->toContain('core.inventory.products', 'core.inventory.warehouses', 'core.inventory.transfers');
});

it('serves the core menu from the database with role visibility', function () {
    syncNavigationCatalog();
    $store = navigationStore();
    $navigation = app(NavigationService::class);
    $manager = navigationUser(UserRole::Manager);
    $cashier = navigationUser(UserRole::Cashier);
    $warehouse = navigationUser(UserRole::Warehouse);

    $managerCodes = collect($navigation->forUser($store, $manager)['sidebar'])
        ->pluck('code')
        ->all();
    $cashierCodes = collect($navigation->forUser($store, $cashier)['sidebar'])
        ->pluck('code')
        ->all();
    $warehouseCodes = collect($navigation->forUser($store, $warehouse)['sidebar'])
        ->pluck('code')
        ->all();

    expect($managerCodes)->toContain('core.dashboard')
        ->and($managerCodes)->toContain('core.inventory')
        ->and($managerCodes)->toContain('core.treasury')
        ->and($managerCodes)->toContain('core.reports')
        ->and($managerCodes)->toContain('core.management')
        ->and($cashierCodes)->toContain('core.sales')
        ->and($cashierCodes)->not->toContain('core.management')
        ->and($cashierCodes)->not->toContain('core.treasury')
        ->and($warehouseCodes)->toContain('core.inventory')
        ->and($warehouseCodes)->not->toContain('core.sales');
});
