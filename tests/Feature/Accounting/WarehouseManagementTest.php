<?php

use App\Enums\UserRole;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, manager: User, default: Warehouse}
 */
function warehouseManagementContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $default = Warehouse::query()
        ->where('branch_id', $branch->id)
        ->where('is_default', true)
        ->firstOrFail();

    return compact('store', 'branch', 'manager', 'default');
}

/**
 * @param  array<string, mixed>  $context
 * @return array<string, mixed>
 */
function warehousePayload(array $context, array $overrides = []): array
{
    return array_replace([
        'code' => 'WAREHOUSE-NEW',
        'name' => 'انبار جدید',
        'location' => 'سالن دوم',
        'is_default' => false,
    ], $overrides);
}

it('renders and creates warehouses', function () {
    $context = warehouseManagementContext();

    $this->actingAs($context['manager'])
        ->get(route('warehouses.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('warehouses/Index')
            ->has('warehouses')
            ->where('branch.id', $context['branch']->id));

    $this->actingAs($context['manager'])
        ->post(route('warehouses.store'), warehousePayload($context))
        ->assertRedirect(route('warehouses.index'))
        ->assertSessionHasNoErrors();

    $warehouse = Warehouse::query()->where('code', 'WAREHOUSE-NEW')->firstOrFail();

    expect($warehouse->branch_id)->toBe($context['branch']->id)
        ->and($warehouse->is_active)->toBeTrue()
        ->and($warehouse->is_default)->toBeFalse()
        ->and($warehouse->name)->toBe('انبار جدید');
});

it('moves the default flag when a new default warehouse is created', function () {
    $context = warehouseManagementContext();

    $this->actingAs($context['manager'])
        ->post(route('warehouses.store'), warehousePayload($context, [
            'code' => 'WAREHOUSE-DEFAULT',
            'name' => 'انبار پیش‌فرض جدید',
            'is_default' => true,
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $newDefault = Warehouse::query()->where('code', 'WAREHOUSE-DEFAULT')->firstOrFail();

    expect($newDefault->is_default)->toBeTrue()
        ->and($context['default']->refresh()->is_default)->toBeFalse();
});

it('updates warehouse identity and location', function () {
    $context = warehouseManagementContext();
    $warehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'WAREHOUSE-EDIT',
        'name' => 'قبل از ویرایش',
        'location' => null,
        'is_default' => false,
        'is_active' => true,
        'activated_on' => now()->toDateString(),
    ]);

    $this->actingAs($context['manager'])
        ->put(route('warehouses.update', $warehouse), [
            'code' => 'WAREHOUSE-EDIT',
            'name' => 'بعد از ویرایش',
            'location' => 'انبار فرعی',
            'is_default' => false,
        ])
        ->assertRedirect(route('warehouses.index'))
        ->assertSessionHasNoErrors();

    expect($warehouse->refresh()->name)->toBe('بعد از ویرایش')
        ->and($warehouse->location)->toBe('انبار فرعی');
});

it('deactivates a warehouse and preserves a default when needed', function () {
    $context = warehouseManagementContext();
    $second = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'WAREHOUSE-SECOND',
        'name' => 'انبار دوم',
        'is_default' => true,
        'is_active' => true,
        'activated_on' => now()->toDateString(),
    ]);
    $context['default']->update(['is_default' => false]);

    $this->actingAs($context['manager'])
        ->patch(route('warehouses.status', $second), ['is_active' => false])
        ->assertRedirect(route('warehouses.index'))
        ->assertSessionHasNoErrors();

    expect($second->refresh()->is_active)->toBeFalse()
        ->and($second->is_default)->toBeFalse()
        ->and($context['default']->refresh()->is_default)->toBeTrue();
});

it('rejects deactivating the last active warehouse', function () {
    $context = warehouseManagementContext();

    $this->actingAs($context['manager'])
        ->patch(route('warehouses.status', $context['default']), ['is_active' => false])
        ->assertSessionHasErrors('warehouse');

    expect($context['default']->refresh()->is_active)->toBeTrue();
});

it('deletes only unused non-default warehouses', function () {
    $context = warehouseManagementContext();
    $unused = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'WAREHOUSE-UNUSED',
        'name' => 'انبار بدون گردش',
        'is_default' => false,
        'is_active' => true,
        'activated_on' => now()->toDateString(),
    ]);
    $used = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'WAREHOUSE-USED',
        'name' => 'انبار دارای گردش',
        'is_default' => false,
        'is_active' => true,
        'activated_on' => now()->toDateString(),
    ]);
    $product = Product::query()->create([
        'code' => 'WAREHOUSE-PRODUCT',
        'name' => 'کالای انبار',
        'unit' => 'عدد',
        'purchase_price' => 10,
        'sale_price' => 20,
        'tax_rate' => 0,
    ]);
    InventoryBalance::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'warehouse_id' => $used->id,
        'product_id' => $product->id,
        'quantity' => 0,
        'average_cost' => 0,
        'inventory_value' => 0,
    ]);

    $this->actingAs($context['manager'])
        ->delete(route('warehouses.destroy', $unused))
        ->assertRedirect(route('warehouses.index'))
        ->assertSessionHasNoErrors();

    expect(Warehouse::query()->whereKey($unused->id)->exists())->toBeFalse();

    $this->actingAs($context['manager'])
        ->delete(route('warehouses.destroy', $used))
        ->assertSessionHasErrors('warehouse');

    expect(Warehouse::query()->whereKey($used->id)->exists())->toBeTrue();

    $this->actingAs($context['manager'])
        ->delete(route('warehouses.destroy', $context['default']))
        ->assertSessionHasErrors('warehouse');

    expect($context['default']->refresh()->exists)->toBeTrue();
});

it('rejects duplicate warehouse codes in the same branch', function () {
    $context = warehouseManagementContext();

    $this->actingAs($context['manager'])
        ->post(route('warehouses.store'), warehousePayload($context, [
            'code' => $context['default']->code,
        ]))
        ->assertSessionHasErrors('warehouse');
});

it('protects warehouse management from cashiers', function () {
    $context = warehouseManagementContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('warehouses.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('warehouses.store'), [])
        ->assertForbidden();
});
