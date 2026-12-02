<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function accountPackSettingsContext(): array
{
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    return compact('store', 'manager');
}

it('shows the active account pack and mappings', function () {
    ['manager' => $manager] = accountPackSettingsContext();

    $this->actingAs($manager)
        ->get(route('account-pack.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/AccountPack')
            ->where('pack.code', 'BASE_IR')
            ->where('pack.version', '2.0.0')
            ->where('pack.items_count', 51)
            ->has('mappings', 38)
            ->has('accounts'));
});

it('updates a mapping and increments its version', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    $class = Account::query()->where('store_id', $store->id)->where('code', '1100')->firstOrFail();
    $override = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
        'code' => '1199',
        'name' => 'صندوق جایگزین',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);

    $this->actingAs($manager)
        ->patch(route('account-pack.update'), [
            'mappings' => ['cash' => $override->id],
        ])
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasNoErrors();

    $mapping = AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail();

    expect($mapping->account_id)->toBe($override->id)
        ->and($mapping->version)->toBe(2);
});

it('rejects a class account as a mapping target', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    $class = Account::query()->where('store_id', $store->id)->where('code', '1100')->firstOrFail();

    $this->actingAs($manager)
        ->from(route('account-pack.edit'))
        ->patch(route('account-pack.update'), [
            'mappings' => ['cash' => $class->id],
        ])
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasErrors('mappings');
});

it('forbids non-managers from account pack settings', function () {
    accountPackSettingsContext();
    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->get(route('account-pack.edit'))
        ->assertForbidden();
});
