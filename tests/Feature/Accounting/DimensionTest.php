<?php

use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\Party;
use App\Models\Store;
use App\Services\Accounting\DimensionService;
use App\Services\Accounting\PostingService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;

function dimensionContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $fiscalYear = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $period = $fiscalYear->periods()->firstOrFail();

    return compact('store', 'branch', 'fiscalYear', 'period');
}

it('seeds system dimension types and source-backed values', function () {
    dimensionContext();

    expect(DimensionType::query()->count())->toBe(6)
        ->and(DimensionType::query()->where('code', 'party')->exists())->toBeTrue()
        ->and(DimensionType::query()->where('code', 'warehouse')->exists())->toBeTrue()
        ->and(DimensionType::query()->where('code', 'treasury_account')->exists())->toBeTrue()
        ->and(DimensionValue::query()->where('source_kind', 'warehouse')->count())->toBeGreaterThan(0)
        ->and(DimensionValue::query()->where('source_kind', 'treasury_account')->count())->toBeGreaterThan(0);
});

it('requires the party dimension on receivable accounts', function () {
    ['store' => $store] = dimensionContext();
    $account = Account::query()->where('store_id', $store->id)->where('code', '1103')->firstOrFail();

    expect(AccountDimensionRequirement::query()
        ->where('account_id', $account->id)
        ->where('required', true)
        ->exists())->toBeTrue();
});

it('creates a stable party dimension value', function () {
    ['store' => $store] = dimensionContext();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'DIM-PARTY-1',
        'name' => 'مشتری تفصیلی',
        'is_active' => true,
    ]);

    $service = app(DimensionService::class);
    $first = $service->partyValue($store, $party);
    $second = $service->partyValue($store, $party);

    expect($first->id)->toBe($second->id)
        ->and($first->party_id)->toBe($party->id)
        ->and($first->code)->toBe('DIM-PARTY-1');
});

it('attaches the party dimension to a journal line', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'DIM-PARTY-2',
        'name' => 'مشتری سند',
        'is_active' => true,
    ]);
    $receivable = Account::query()->where('store_id', $store->id)->where('code', '1103')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-DIM-1',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند تفصیلی',
    ], [
        ['account_id' => $receivable->id, 'party_id' => $party->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    $line = $entry->lines()->where('party_id', $party->id)->firstOrFail();
    $dimension = $line->dimensions()->with('value')->firstOrFail();

    expect($dimension->type->code)->toBe('party')
        ->and($dimension->value->party_id)->toBe($party->id)
        ->and($dimension->value_code_snapshot)->toBe('DIM-PARTY-2');
});
