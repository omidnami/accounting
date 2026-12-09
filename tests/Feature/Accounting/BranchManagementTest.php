<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{store: Store, branch: Branch, warehouse: Warehouse, manager: User}
 */
function singleLocationContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $warehouse = $branch->warehouses()
        ->where('is_default', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill([
        'role' => UserRole::Manager,
        'branch_id' => $branch->id,
    ])->save();

    return compact('store', 'branch', 'warehouse', 'manager');
}

it('exposes branch management and switching to managers', function () {
    $this->get(route('branches.index'))->assertRedirect(route('login'));

    $context = singleLocationContext();

    $this->actingAs($context['manager'])
        ->get(route('branches.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('branches/Index'));

    $this->actingAs($context['manager'])
        ->post(route('branches.store'), [
            'code' => 'SECOND',
            'name' => 'شعبه دوم',
            'activated_on' => $context['branch']->activated_on?->toDateString(),
        ])
        ->assertRedirect(route('branches.index'))
        ->assertSessionHasNoErrors();

    $second = Branch::query()->where('code', 'SECOND')->firstOrFail();

    $this->actingAs($context['manager'])
        ->post(route('branches.zero-opening', $second))
        ->assertRedirect();

    $this->actingAs($context['manager'])
        ->patch(route('branches.status', $second), ['is_active' => true])
        ->assertRedirect();

    $this->actingAs($context['manager'])
        ->patch(route('branches.switch'), ['branch_id' => $second->id])
        ->assertRedirect(route('dashboard'));

    expect(session('active_branch_id'))->toBe($second->id);
});

it('records branch policy changes in the audit log', function () {
    $context = singleLocationContext();

    $this->actingAs($context['manager'])
        ->put(route('branches.update', $context['branch']), [
            'code' => $context['branch']->code,
            'name' => $context['branch']->name,
            'phone' => $context['branch']->phone,
            'address' => $context['branch']->address,
            'allow_presale' => false,
            'default_supplier_id' => null,
            'activated_on' => $context['branch']->activated_on?->toDateString(),
        ])
        ->assertRedirect(route('branches.index'))
        ->assertSessionHasNoErrors();

    expect($context['branch']->refresh()->allow_presale)->toBeFalse()
        ->and(AuditLog::query()
            ->where('event', 'branch_settings_updated')
            ->where('auditable_id', $context['branch']->id)
            ->exists())->toBeTrue();
});

it('creates a draft branch, activates it and deletes it over HTTP', function () {
    $context = singleLocationContext();

    $this->actingAs($context['manager'])
        ->post(route('branches.store'), [
            'code' => 'DRAFT-HTTP',
            'name' => 'شعبه پیش‌نویس HTTP',
            'status' => 'draft',
        ])
        ->assertRedirect(route('branches.index'))
        ->assertSessionHasNoErrors();

    $branch = Branch::query()->where('code', 'DRAFT-HTTP')->firstOrFail();

    expect($branch->is_active)->toBeFalse()
        ->and($branch->lifecycle_status->value)->toBe('draft');

    $this->actingAs($context['manager'])
        ->post(route('branches.zero-opening', $branch))
        ->assertRedirect();

    $this->actingAs($context['manager'])
        ->patch(route('branches.status', $branch), ['is_active' => true])
        ->assertRedirect();

    expect($branch->refresh()->is_active)->toBeTrue()
        ->and($branch->lifecycle_status->value)->toBe('active');

    $this->actingAs($context['manager'])
        ->patch(route('branches.status', $branch), ['is_active' => false])
        ->assertRedirect();

    $this->actingAs($context['manager'])
        ->delete(route('branches.destroy', $branch))
        ->assertRedirect(route('branches.index'));

    expect(Branch::query()->whereKey($branch->id)->exists())->toBeFalse();
});

it('uses the employee assigned active branch instead of stale session data', function () {
    $context = singleLocationContext();
    $second = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'SECOND',
        'name' => 'شعبه قدیمی',
        'is_default' => false,
        'is_active' => true,
    ]);
    $secondWarehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $second->id,
        'code' => 'MAIN',
        'name' => 'انبار شعبه قدیمی',
        'is_default' => true,
        'is_active' => true,
    ]);
    $context['manager']->forceFill(['branch_id' => $second->id])->save();

    $this->actingAs($context['manager'])
        ->withSession(['active_branch_id' => $second->id])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('branch_context.current.id', $second->id)
            ->where('branch_context.can_switch', true)
            ->where('auth.user.id', $context['manager']->id));

    $this->actingAs($context['manager'])
        ->withSession(['active_branch_id' => $second->id])
        ->get(route('sales.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('sales/Create')
            ->where('defaults.warehouse_id', $secondWarehouse->id)
            ->has('warehouses', 1)
            ->where('warehouses.0.id', $secondWarehouse->id));
});

it('creates and updates employees with their primary branch', function () {
    $context = singleLocationContext();
    $second = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'SECOND',
        'name' => 'شعبه قدیمی',
        'is_default' => false,
        'is_active' => true,
    ]);

    $this->actingAs($context['manager'])
        ->post(route('users.store'), [
            'name' => 'صندوق‌دار فروشگاه',
            'email' => 'cashier@example.com',
            'role' => UserRole::Cashier->value,
            'branch_id' => $second->id,
            'password' => 'Secure-Pass-123',
            'password_confirmation' => 'Secure-Pass-123',
            'version' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $employee = User::query()
        ->where('email', 'cashier@example.com')
        ->firstOrFail();

    expect($employee->branch_id)->toBe($second->id)
        ->and($employee->role)->toBe(UserRole::Cashier);

    $this->actingAs($context['manager'])
        ->put(route('users.update', $employee), [
            'name' => 'صندوق‌دار فروشگاه',
            'email' => 'cashier@example.com',
            'role' => UserRole::Cashier->value,
            'branch_id' => $second->id,
            'version' => $employee->version,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    expect($employee->refresh()->branch_id)->toBe($second->id);
});
