<?php

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Module;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\ModuleLifecycleService;
use App\Modules\PermissionService;
use App\Modules\PermissionSynchronizer;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function permissionStore(): Store
{
    return Store::query()->where('code', 'MAIN')->firstOrFail();
}

function permissionUser(UserRole $role): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'role' => $role,
        'email_verified_at' => now(),
    ])->save();

    return $user;
}

function syncPermissionCatalog(): void
{
    app(ModuleCatalogSynchronizer::class)->sync();
    app(PermissionSynchronizer::class)->seedSystemRoles();
}

it('registers module permissions and seeds system role grants', function () {
    syncPermissionCatalog();

    expect(Permission::query()->where('code', 'pos.session.open')->exists())->toBeTrue()
        ->and(Permission::query()->where('code', 'pos.check.resolve')->exists())->toBeTrue()
        ->and(Permission::query()->where('code', 'core.modules.lifecycle.manage')->exists())->toBeTrue()
        ->and(Role::query()->where('code', 'manager')->exists())->toBeTrue()
        ->and(RolePermission::query()
            ->whereHas('role', fn ($query) => $query->where('code', 'cashier'))
            ->whereHas('permission', fn ($query) => $query->where('code', 'pos.sale.checkout'))
            ->exists())->toBeTrue()
        ->and(RolePermission::query()
            ->whereHas('role', fn ($query) => $query->where('code', 'warehouse'))
            ->exists())->toBeFalse();
});

it('resolves effective permissions per role and module state', function () {
    syncPermissionCatalog();
    $store = permissionStore();
    $service = app(PermissionService::class);
    $manager = permissionUser(UserRole::Manager);
    $cashier = permissionUser(UserRole::Cashier);
    $warehouse = permissionUser(UserRole::Warehouse);

    expect($service->allows($manager, 'pos.sale.checkout', $store))->toBeTrue()
        ->and($service->allows($cashier, 'pos.sale.checkout', $store))->toBeTrue()
        ->and($service->allows($cashier, 'pos.check.resolve', $store))->toBeFalse()
        ->and($service->allows($warehouse, 'pos.sale.checkout', $store))->toBeFalse()
        ->and($service->allows($manager, 'core.modules.lifecycle.manage', $store))->toBeTrue();

    app(ModuleLifecycleService::class)->disable($store, 'pos', $manager);

    expect($service->allows($manager, 'pos.sale.checkout', $store))->toBeFalse()
        ->and($service->allows($manager, 'core.modules.lifecycle.manage', $store))->toBeTrue();
});

it('enforces permissions on routes and module ui contributions', function () {
    app(StoreSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    syncPermissionCatalog();
    $store = permissionStore();
    $manager = permissionUser(UserRole::Manager);
    $cashier = permissionUser(UserRole::Cashier);
    $warehouse = permissionUser(UserRole::Warehouse);
    $branch = Branch::query()->where('store_id', $store->id)->orderByDesc('is_default')->first();
    $cashier->forceFill(['branch_id' => $branch?->id])->save();

    $this->actingAs($manager)
        ->get(route('module-settings.edit'))
        ->assertOk();

    $this->actingAs($cashier)
        ->get(route('module-settings.edit'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get(route('pos.index'))
        ->assertOk();

    $this->actingAs($warehouse)
        ->get(route('pos.index'))
        ->assertForbidden();

    $this->actingAs($warehouse)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('module_ui', fn ($items): bool => collect($items)->every(
                fn (array $item): bool => $item['module'] !== 'pos',
            )));

    $this->actingAs($cashier)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('module_ui', fn ($items): bool => collect($items)->contains(
                fn (array $item): bool => $item['module'] === 'pos',
            )));
});

it('keeps grants when a module is disabled', function () {
    syncPermissionCatalog();
    $store = permissionStore();
    $manager = permissionUser(UserRole::Manager);
    $before = RolePermission::query()->count();

    app(ModuleLifecycleService::class)->disable($store, 'pos', $manager);

    expect(RolePermission::query()->count())->toBe($before)
        ->and(Role::query()->where('code', 'cashier')->exists())->toBeTrue()
        ->and(Permission::query()->where('code', 'pos.sale.checkout')->exists())->toBeTrue();
});

it('does not grant a disabled module permission through legacy fallback', function () {
    syncPermissionCatalog();
    $store = permissionStore();
    $manager = permissionUser(UserRole::Manager);

    app(ModuleLifecycleService::class)->disable($store, 'pos', $manager);

    expect($manager->canPermission('pos.session.open', $store))->toBeFalse();
});

it('keeps the module catalog permission on core', function () {
    syncPermissionCatalog();
    $core = Module::query()->where('code', 'core')->firstOrFail();
    $permission = Permission::query()->where('code', 'core.modules.lifecycle.manage')->firstOrFail();

    expect((int) $permission->module_id)->toBe((int) $core->id);
});

it('enforces the granted scope and branch binding', function () {
    app(StoreSeeder::class)->run();
    syncPermissionCatalog();

    $store = permissionStore();
    $user = permissionUser(UserRole::Cashier);
    $branch = Branch::query()->where('store_id', $store->id)->firstOrFail();
    $permission = Permission::query()->where('code', 'pos.session.open')->firstOrFail();
    $role = Role::query()->where('code', 'cashier')->firstOrFail();

    RolePermission::query()
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->update(['scope' => 'branch']);

    $service = app(PermissionService::class);

    expect($service->allows($user, 'pos.session.open', $store))->toBeFalse()
        ->and($service->allows($user, 'pos.session.open', $store, $branch->id))->toBeFalse();

    $user->forceFill(['branch_id' => $branch->id])->save();

    expect($service->allows($user->refresh(), 'pos.session.open', $store, $branch->id))->toBeTrue()
        ->and($service->allows($user, 'pos.session.open', $store, $branch->id + 999))->toBeFalse();
});
