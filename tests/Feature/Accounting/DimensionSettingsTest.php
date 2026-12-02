<?php

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function dimensionSettingsContext(): array
{
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();
    $project = DimensionType::query()->where('code', 'project')->firstOrFail();

    return compact('store', 'manager', 'project');
}

it('shows manageable dimension types', function () {
    ['manager' => $manager] = dimensionSettingsContext();

    $this->actingAs($manager)
        ->get(route('dimension-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Dimensions')
            ->has('types', 3));
});

it('creates a custom dimension value', function () {
    ['store' => $store, 'manager' => $manager, 'project' => $project] = dimensionSettingsContext();

    $this->actingAs($manager)
        ->post(route('dimension-settings.store'), [
            'dimension_type_id' => $project->id,
            'code' => 'prj-001',
            'name' => 'پروژهٔ آزمایشی',
        ])
        ->assertRedirect(route('dimension-settings.edit'))
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('dimension_values', [
        'store_id' => $store->id,
        'dimension_type_id' => $project->id,
        'code' => 'PRJ-001',
        'name' => 'پروژهٔ آزمایشی',
    ]);
});

it('updates and deletes an unused dimension value', function () {
    ['store' => $store, 'manager' => $manager, 'project' => $project] = dimensionSettingsContext();
    $value = DimensionValue::query()->create([
        'dimension_type_id' => $project->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'PRJ-002',
        'name' => 'نام قبلی',
        'is_active' => true,
        'version' => 1,
    ]);

    $this->actingAs($manager)
        ->patch(route('dimension-settings.update', $value), [
            'code' => 'PRJ-002',
            'name' => 'نام جدید',
            'is_active' => true,
        ])
        ->assertRedirect(route('dimension-settings.edit'));

    expect($value->refresh()->name)->toBe('نام جدید');

    $this->actingAs($manager)
        ->delete(route('dimension-settings.destroy', $value))
        ->assertRedirect(route('dimension-settings.edit'));

    expect(DimensionValue::query()->whereKey($value->id)->exists())->toBeFalse();
});

it('rejects duplicate dimension codes', function () {
    ['manager' => $manager, 'project' => $project] = dimensionSettingsContext();
    $payload = [
        'dimension_type_id' => $project->id,
        'code' => 'DUP-1',
        'name' => 'تکراری',
    ];

    $this->actingAs($manager)->post(route('dimension-settings.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($manager)->post(route('dimension-settings.store'), $payload)->assertSessionHasErrors('code');
});

it('forbids non-managers from dimension settings', function () {
    dimensionSettingsContext();
    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->get(route('dimension-settings.edit'))
        ->assertForbidden();
});


it('stores cost and profit center requirements for an account', function () {
    ['store' => $store, 'manager' => $manager] = dimensionSettingsContext();
    $account = Account::query()->where('store_id', $store->id)->where('code', '5102')->firstOrFail();
    $costType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();

    $this->actingAs($manager)
        ->patch(route('dimension-settings.requirements'), [
            'requirements' => [
                $account->id => ['cost_center' => true, 'profit_center' => false],
            ],
        ])
        ->assertRedirect(route('dimension-settings.edit'));

    expect(AccountDimensionRequirement::query()
        ->where('account_id', $account->id)
        ->where('dimension_type_id', $costType->id)
        ->where('required', true)
        ->exists())->toBeTrue();
});


it('creates a new requirement version and does not duplicate unchanged values', function () {
    ['store' => $store, 'manager' => $manager] = dimensionSettingsContext();
    $account = Account::query()->where('store_id', $store->id)->where('code', '5102')->firstOrFail();
    $costType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    AccountDimensionRequirement::query()->create([
        'account_id' => $account->id,
        'store_id' => $store->id,
        'dimension_type_id' => $costType->id,
        'required' => false,
        'version' => 2,
        'effective_from' => '2026-01-01',
    ]);

    $payload = ['requirements' => [$account->id => ['cost_center' => true, 'profit_center' => false]]];

    $this->actingAs($manager)
        ->patch(route('dimension-settings.requirements'), $payload)
        ->assertRedirect(route('dimension-settings.edit'));

    $latest = AccountDimensionRequirement::query()
        ->where('account_id', $account->id)
        ->where('dimension_type_id', $costType->id)
        ->orderByDesc('version')
        ->firstOrFail();

    expect($latest->version)->toBe(3)
        ->and($latest->required)->toBeTrue();

    $this->actingAs($manager)
        ->patch(route('dimension-settings.requirements'), $payload)
        ->assertRedirect(route('dimension-settings.edit'));

    expect(AccountDimensionRequirement::query()
        ->where('account_id', $account->id)
        ->where('dimension_type_id', $costType->id)
        ->count())->toBe(2);
});
