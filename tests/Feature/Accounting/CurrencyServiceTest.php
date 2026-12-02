<?php

use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\Store;
use App\Services\Accounting\CurrencyService;
use Carbon\CarbonImmutable;

function currencyStore(string $code = 'IRR'): array
{
    $currency = Currency::query()->firstOrCreate(
        ['code' => $code],
        [
            'name' => $code,
            'precision' => 2,
            'is_active' => true,
        ],
    );

    $store = Store::query()->create([
        'code' => 'STORE-'.$code,
        'name' => 'فروشگاه آزمایشی',
        'currency' => $code,
        'base_currency_id' => $currency->id,
    ]);

    return [$store, $currency];
}

it('resolves the base currency from the store', function () {
    [$store, $currency] = currencyStore();

    expect(app(CurrencyService::class)->baseCurrency($store)->is($currency))->toBeTrue()
        ->and($store->refresh()->base_currency_id)->toBe($currency->id);
});

it('falls back to the legacy store currency code', function () {
    $currency = Currency::query()->firstOrCreate(
        ['code' => 'IRR'],
        [
            'name' => 'ریال ایران',
            'precision' => 2,
            'is_active' => true,
        ],
    );

    $store = Store::query()->create([
        'code' => 'LEGACY',
        'name' => 'فروشگاه قدیمی',
        'currency' => 'IRR',
    ]);

    expect(app(CurrencyService::class)->baseCurrency($store)->is($currency))->toBeTrue();
});

it('converts foreign currency to base and back', function () {
    [$store, $irr] = currencyStore();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    CurrencyRate::query()->create([
        'base_currency_id' => $irr->id,
        'quote_currency_id' => $usd->id,
        'rate' => '1000000',
        'effective_at' => '2026-12-01 00:00:00',
    ]);

    $service = app(CurrencyService::class);
    $at = CarbonImmutable::parse('2026-12-01 12:00:00');

    expect($service->convert('100', $usd, $irr, $store, $at))->toBe('100000000.00')
        ->and($service->convert('100000000', $irr, $usd, $store, $at))->toBe('100.00')
        ->and($service->convert('250', $usd, $usd, $store, $at))->toBe('250.00');
});

it('uses the latest rate effective at the document date', function () {
    [$store, $irr] = currencyStore();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    CurrencyRate::query()->create([
        'base_currency_id' => $irr->id,
        'quote_currency_id' => $usd->id,
        'rate' => '900000',
        'effective_at' => '2026-11-01 00:00:00',
    ]);
    CurrencyRate::query()->create([
        'base_currency_id' => $irr->id,
        'quote_currency_id' => $usd->id,
        'rate' => '1000000',
        'effective_at' => '2026-12-01 00:00:00',
    ]);

    $service = app(CurrencyService::class);

    expect($service->convert('10', $usd, $irr, $store, CarbonImmutable::parse('2026-11-15')))->toBe('9000000.00')
        ->and($service->convert('10', $usd, $irr, $store, CarbonImmutable::parse('2026-12-02')))->toBe('10000000.00');
});

it('rejects conversion when no rate is available', function () {
    [$store] = currencyStore();
    $eur = Currency::query()->create([
        'code' => 'EUR',
        'name' => 'یورو',
        'precision' => 2,
        'is_active' => true,
    ]);

    app(CurrencyService::class)->convert(
        '10',
        $eur,
        app(CurrencyService::class)->baseCurrency($store),
        $store,
        CarbonImmutable::parse('2026-12-01'),
    );
})->throws(\DomainException::class);

it('snapshots original and base amounts', function () {
    [$store, $irr] = currencyStore();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    CurrencyRate::query()->create([
        'base_currency_id' => $irr->id,
        'quote_currency_id' => $usd->id,
        'rate' => '1000000',
        'effective_at' => '2026-12-01 00:00:00',
    ]);

    $snapshot = app(CurrencyService::class)->snapshot(
        '125.5',
        $usd,
        $store,
        CarbonImmutable::parse('2026-12-01 12:00:00'),
    );

    expect($snapshot)->toBe([
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000.00000000',
        'original_amount' => '125.5000',
        'base_amount' => '125500000.00',
    ]);
});

it('snapshots base currency without a rate row', function () {
    [$store, $irr] = currencyStore();

    $snapshot = app(CurrencyService::class)->snapshot(
        '500000',
        $irr,
        $store,
        CarbonImmutable::parse('2026-12-01'),
    );

    expect($snapshot)->toBe([
        'currency_id' => $irr->id,
        'exchange_rate_snapshot' => '1.00000000',
        'original_amount' => '500000.0000',
        'base_amount' => '500000.00',
    ]);
});
