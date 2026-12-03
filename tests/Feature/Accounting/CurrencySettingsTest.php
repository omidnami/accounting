<?php

use App\Enums\JournalEntryKind;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\JournalEntry;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{store: Store, branch: Branch, manager: User}
 */
function currencySettingsContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill([
        'role' => UserRole::Manager,
        'branch_id' => $branch->id,
    ])->save();

    return compact('store', 'branch', 'manager');
}

it('shows currency settings to a manager', function () {
    ['manager' => $manager] = currencySettingsContext();

    $this->actingAs($manager)
        ->get(route('currency-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Currency')
            ->has('base_currency')
            ->has('currencies')
            ->has('rates'));
});

it('creates a currency', function () {
    ['manager' => $manager] = currencySettingsContext();

    $this->actingAs($manager)
        ->post(route('currency-settings.store'), [
            'code' => 'USD',
            'name' => 'دلار آمریکا',
            'symbol' => '$',
            'precision' => 2,
        ])
        ->assertRedirect(route('currency-settings.edit'));

    $this->assertDatabaseHas('currencies', [
        'code' => 'USD',
        'name' => 'دلار آمریکا',
    ]);
});

it('stores a historical exchange rate', function () {
    ['store' => $store, 'manager' => $manager] = currencySettingsContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    $this->actingAs($manager)
        ->post(route('currency-settings.rates.store'), [
            'quote_currency_id' => $usd->id,
            'rate' => '1000000',
            'effective_at' => '2026-12-01',
            'source' => 'بانک مرکزی',
        ])
        ->assertRedirect(route('currency-settings.edit'));

    $this->assertDatabaseHas('currency_rates', [
        'base_currency_id' => $store->base_currency_id,
        'quote_currency_id' => $usd->id,
        'rate' => '1000000.00000000',
    ]);
});

it('changes the base currency before any document or rate exists', function () {
    ['store' => $store, 'manager' => $manager] = currencySettingsContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    $this->actingAs($manager)
        ->patch(route('currency-settings.base'), [
            'base_currency_id' => $usd->id,
        ])
        ->assertRedirect(route('currency-settings.edit'));

    expect($store->refresh()->base_currency_id)->toBe($usd->id)
        ->and($store->currency)->toBe('USD');
});

it('blocks base currency change after a document exists', function () {
    ['store' => $store, 'branch' => $branch, 'manager' => $manager] = currencySettingsContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    $fiscalYear = DB::table('fiscal_years')->where('store_id', $store->id)->first();
    $period = DB::table('accounting_periods')->where('fiscal_year_id', $fiscalYear->id)->first();

    JournalEntry::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-LOCK-1',
        'entry_date' => CarbonImmutable::parse($period->starts_on)->toDateString(),
        'description' => 'سند قفل ارز پایه',
        'entry_kind' => JournalEntryKind::Manual,
    ]);

    $this->actingAs($manager)
        ->from(route('currency-settings.edit'))
        ->patch(route('currency-settings.base'), [
            'base_currency_id' => $usd->id,
        ])
        ->assertRedirect(route('currency-settings.edit'))
        ->assertSessionHasErrors('base_currency_id');

    expect($store->refresh()->base_currency_id)->not->toBe($usd->id);
});

it('forbids non-managers from currency settings', function () {
    currencySettingsContext();
    $employee = User::factory()->create();
    $employee->forceFill(['role' => UserRole::Warehouse])->save();

    $this->actingAs($employee)
        ->get(route('currency-settings.edit'))
        ->assertForbidden();
});

it('updates a rate when the same currency and date are submitted again', function () {
    ['store' => $store, 'manager' => $manager] = currencySettingsContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    CurrencyRate::query()->create([
        'base_currency_id' => $store->base_currency_id,
        'quote_currency_id' => $usd->id,
        'rate' => '900000',
        'effective_at' => '2026-12-01 00:00:00',
    ]);

    $this->actingAs($manager)
        ->post(route('currency-settings.rates.store'), [
            'quote_currency_id' => $usd->id,
            'rate' => '1000000',
            'effective_at' => '2026-12-01',
        ])
        ->assertRedirect(route('currency-settings.edit'));

    $updated = CurrencyRate::query()->where('quote_currency_id', $usd->id)->firstOrFail();

    expect(CurrencyRate::query()->where('quote_currency_id', $usd->id)->count())->toBe(1)
        ->and($updated->rate)->toBe('1000000.00000000')
        ->and(AuditLog::query()
            ->where('event', 'updated')
            ->where('auditable_id', $updated->id)
            ->where('auditable_type', $updated->getMorphClass())
            ->exists())->toBeTrue();
});
