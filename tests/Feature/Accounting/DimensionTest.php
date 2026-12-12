<?php

use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\DimensionService;
use App\Services\Accounting\ManualJournalService;
use App\Services\Accounting\PostingService;
use App\Services\Reporting\AccountLedgerReportService;
use App\Services\Reporting\DimensionSummaryReportService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\DB;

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

    expect(DimensionType::query()->count())->toBe(7)
        ->and(DimensionType::query()->where('code', 'party')->exists())->toBeTrue()
        ->and(DimensionType::query()->where('code', 'branch')->exists())->toBeTrue()
        ->and(DimensionType::query()->where('code', 'warehouse')->exists())->toBeTrue()
        ->and(DimensionType::query()->where('code', 'treasury_account')->exists())->toBeTrue()
        ->and(DimensionValue::query()->where('source_kind', 'branch')->count())->toBeGreaterThan(0)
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

it('attaches a requested custom dimension to a journal line', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'DIM-PARTY-3',
        'name' => 'مشتری پروژه',
        'is_active' => true,
    ]);
    $receivable = Account::query()->where('store_id', $store->id)->where('code', '1103')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $project = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'PROJECT-1',
        'name' => 'پروژهٔ نمونه',
        'is_active' => true,
        'version' => 1,
    ]);

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-DIM-2',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند پروژه',
    ], [
        [
            'account_id' => $receivable->id,
            'party_id' => $party->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $projectType->id, 'dimension_value_id' => $project->id],
            ],
        ],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    $line = $entry->lines()->where('party_id', $party->id)->firstOrFail();
    $dimension = $line->dimensions()->where('dimension_type_id', $projectType->id)->firstOrFail();

    expect($dimension->value_code_snapshot)->toBe('PROJECT-1')
        ->and($dimension->value_name_snapshot)->toBe('پروژهٔ نمونه');
});

it('stores dimensions submitted through a manual journal', function () {
    ['store' => $store, 'branch' => $branch, 'period' => $period] = dimensionContext();
    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();
    $prepaid = Account::query()->where('store_id', $store->id)->where('code', '1105')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $project = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'MANUAL-PROJECT',
        'name' => 'پروژهٔ سند دستی',
        'is_active' => true,
        'version' => 1,
    ]);

    $entry = app(ManualJournalService::class)->createDraft($store, [
        'entry_kind' => 'manual',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند دستی با تفصیلی',
        'lines' => [
            [
                'account_id' => $prepaid->id,
                'debit' => '50',
                'credit' => '0',
                'dimensions' => [
                    ['dimension_type_id' => $projectType->id, 'dimension_value_id' => $project->id],
                ],
            ],
            ['account_id' => $sales->id, 'debit' => '0', 'credit' => '50'],
        ],
    ], $user, $branch);

    $line = $entry->lines()->where('account_id', $prepaid->id)->firstOrFail();

    expect($line->dimensions()->where('dimension_type_id', $projectType->id)->exists())->toBeTrue();
});

it('attaches the warehouse dimension to inventory lines', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $inventory = Account::query()->where('store_id', $store->id)->where('code', '1104')->firstOrFail();
    $capital = Account::query()->where('store_id', $store->id)->where('code', '3101')->firstOrFail();

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-DIM-WH',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند انبار',
        'warehouse_id' => $warehouse->id,
    ], [
        ['account_id' => $inventory->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $capital->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    $line = $entry->lines()->where('account_id', $inventory->id)->firstOrFail();

    expect($line->dimensions()->where('value_code_snapshot', $warehouse->code)->exists())->toBeTrue();
});

it('attaches the treasury dimension to treasury lines', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $treasury = TreasuryAccount::query()->where('store_id', $store->id)->where('type', 'cash')->firstOrFail();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $capital = Account::query()->where('store_id', $store->id)->where('code', '3101')->firstOrFail();

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-DIM-TR',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند خزانه',
        'treasury_account_id' => $treasury->id,
    ], [
        ['account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $capital->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    $line = $entry->lines()->where('account_id', $cash->id)->firstOrFail();

    expect($line->dimensions()->where('value_code_snapshot', $treasury->code)->exists())->toBeTrue();
});

it('filters an account ledger by dimension value', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $projectA = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'FILTER-A',
        'name' => 'پروژه الف',
        'is_active' => true,
        'version' => 1,
    ]);
    $projectB = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'FILTER-B',
        'name' => 'پروژه ب',
        'is_active' => true,
        'version' => 1,
    ]);

    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();

    foreach ([[1, $projectA, '100'], [2, $projectB, '200']] as [$index, $project, $amount]) {
        app(PostingService::class)->post([
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'accounting_period_id' => $period->id,
            'entry_number' => 'JE-FILTER-'.$index,
            'entry_date' => $period->starts_on->toDateString(),
            'description' => 'سند فیلتر',
        ], [
            [
                'account_id' => $cash->id,
                'debit' => $amount,
                'credit' => '0.00',
                'dimensions' => [
                    ['dimension_type_id' => $projectType->id, 'dimension_value_id' => $project->id],
                ],
            ],
            ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => $amount],
        ], $user);
    }

    $ledger = app(AccountLedgerReportService::class)->report(
        $cash,
        $store->id,
        $period->starts_on->toDateString(),
        $period->ends_on->toDateString(),
        $branch->id,
        $projectType->id,
        $projectA->id,
    );

    expect($ledger['debit_total'])->toBe('100.00')
        ->and($ledger['rows'])->toHaveCount(1);
});

it('requires a configured dimension on posting', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $project = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'REQUIRED-PROJECT',
        'name' => 'پروژهٔ اجباری',
        'is_active' => true,
        'version' => 1,
    ]);
    AccountDimensionRequirement::query()->create([
        'account_id' => $sales->id,
        'store_id' => $store->id,
        'dimension_type_id' => $projectType->id,
        'required' => true,
        'version' => 1,
    ]);
    $attributes = [
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-REQ-1',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند الزام تفصیلی',
    ];
    $without = [
        ['account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ];

    expect(fn () => app(PostingService::class)->createDraft($attributes, $without))
        ->toThrow(DomainException::class);

    $with = [
        ['account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00'],
        [
            'account_id' => $sales->id,
            'debit' => '0.00',
            'credit' => '100.00',
            'dimensions' => [
                ['dimension_type_id' => $projectType->id, 'dimension_value_id' => $project->id],
            ],
        ],
    ];

    $entry = app(PostingService::class)->createDraft($attributes, $with);

    expect($entry->lines()->where('account_id', $sales->id)->firstOrFail()
        ->dimensions()->where('dimension_type_id', $projectType->id)->exists())->toBeTrue();
});

it('rejects a dimension value from another branch', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $otherBranch = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'DIM-BR-2',
        'name' => 'شعبه دوم',
        'is_active' => true,
    ]);
    $otherWarehouse = Warehouse::query()->create([
        'store_id' => $store->id,
        'branch_id' => $otherBranch->id,
        'code' => 'DIM-WH-2',
        'name' => 'انبار شعبه دوم',
        'is_active' => true,
    ]);
    $warehouseType = DimensionType::query()->where('code', 'warehouse')->firstOrFail();
    $warehouseValue = app(DimensionService::class)->warehouseValue($store, $otherWarehouse);
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();

    expect(fn () => app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-BRANCH-DIM',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند شعبهٔ نامناسب',
    ], [
        [
            'account_id' => $cash->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $warehouseType->id, 'dimension_value_id' => $warehouseValue->id],
            ],
        ],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]))->toThrow(DomainException::class);
});

it('copies currency and custom dimensions on reversal', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $project = DimensionValue::query()->create([
        'dimension_type_id' => $projectType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'REVERSAL-PROJECT',
        'name' => 'پروژهٔ ابطال',
        'is_active' => true,
        'version' => 1,
    ]);
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();

    $entry = app(PostingService::class)->post([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-REV-DIM',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند ابطال تفصیلی',
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000',
    ], [
        [
            'account_id' => $cash->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $projectType->id, 'dimension_value_id' => $project->id],
            ],
        ],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ], $user);

    $reversal = app(PostingService::class)->postReversal($entry, $user);
    $line = $reversal->lines()->where('account_id', $cash->id)->firstOrFail();

    expect($reversal->currency_id)->toBe($usd->id)
        ->and($reversal->exchange_rate_snapshot)->toBe('1000000.00000000')
        ->and($line->dimensions()->where('dimension_type_id', $projectType->id)->exists())->toBeTrue();
});

it('keeps branch_scope_id in sync with branch_id', function () {
    ['store' => $store, 'branch' => $branch] = dimensionContext();
    $type = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $value = DimensionValue::query()->create([
        'dimension_type_id' => $type->id,
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'source_kind' => 'custom',
        'code' => 'CC-BRANCH',
        'name' => 'مرکز هزینهٔ شعبه',
        'is_active' => true,
        'version' => 1,
    ]);

    expect($value->branch_scope_id)->toBe($branch->id);
});

it('rejects a party dimension when the line has no party', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'DIM-NO-PARTY',
        'name' => 'طرف بدون اتصال',
        'is_active' => true,
    ]);
    $partyType = DimensionType::query()->where('code', 'party')->firstOrFail();
    $partyValue = app(DimensionService::class)->partyValue($store, $party);
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();

    expect(fn () => app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-NO-PARTY-DIM',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند بدون طرف‌حساب',
    ], [
        [
            'account_id' => $cash->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $partyType->id, 'dimension_value_id' => $partyValue->id],
            ],
        ],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]))->toThrow(DomainException::class);
});

it('rejects a default dimension value with the wrong type', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();
    $costCenterType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $wrongDefault = DimensionValue::query()->create([
        'dimension_type_id' => $costCenterType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'WRONG-DEFAULT',
        'name' => 'پیش‌فرض اشتباه',
        'is_active' => true,
        'version' => 1,
    ]);
    AccountDimensionRequirement::query()->create([
        'account_id' => $sales->id,
        'store_id' => $store->id,
        'dimension_type_id' => $projectType->id,
        'required' => true,
        'default_dimension_value_id' => $wrongDefault->id,
        'version' => 1,
    ]);

    expect(fn () => app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-WRONG-DEFAULT',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند پیش‌فرض اشتباه',
    ], [
        ['account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]))->toThrow(DomainException::class);
});

it('snapshots the mapping key and account pack version on journal lines', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'SNAPSHOT-PARTY',
        'name' => 'مشتری snapshot',
        'is_active' => true,
    ]);
    $receivable = Account::query()->where('store_id', $store->id)->where('code', '1103')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-MAPPING-SNAPSHOT',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند snapshot نگاشت',
    ], [
        ['account_id' => $receivable->id, 'party_id' => $party->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    $line = $entry->lines()->where('account_id', $receivable->id)->firstOrFail();

    expect($line->mapping_key_snapshot)->toBe('accounts_receivable')
        ->and($line->account_pack_version_snapshot)->toBe('2.0.0');
});

it('summarizes posted lines by cost center and unassigned lines', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $rent = Account::query()->where('store_id', $store->id)->where('code', '5102')->firstOrFail();
    $costType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $centerA = DimensionValue::query()->create([
        'dimension_type_id' => $costType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'CC-A',
        'name' => 'مرکز الف',
        'is_active' => true,
        'version' => 1,
    ]);
    $centerB = DimensionValue::query()->create([
        'dimension_type_id' => $costType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'CC-B',
        'name' => 'مرکز ب',
        'is_active' => true,
        'version' => 1,
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();

    foreach ([[1, $centerA, '100'], [2, $centerB, '200'], [3, null, '50']] as [$index, $center, $amount]) {
        $dimensions = $center === null ? [] : [
            ['dimension_type_id' => $costType->id, 'dimension_value_id' => $center->id],
        ];

        app(PostingService::class)->post([
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'accounting_period_id' => $period->id,
            'entry_number' => 'JE-CC-'.$index,
            'entry_date' => $period->starts_on->toDateString(),
            'description' => 'سند مرکز هزینه',
        ], [
            [
                'account_id' => $rent->id,
                'debit' => $amount,
                'credit' => '0.00',
                'dimensions' => $dimensions,
            ],
            ['account_id' => $cash->id, 'debit' => '0.00', 'credit' => $amount],
        ], $user);
    }

    $report = app(DimensionSummaryReportService::class)->report(
        $store,
        $period->starts_on->toDateString(),
        $period->ends_on->toDateString(),
        $branch->id,
        'cost_center',
    );

    expect($report['rows'])->toHaveCount(2)
        ->and($report['rows'][0]['code'])->toBe('CC-A')
        ->and($report['rows'][0]['debit'])->toBe('100.00')
        ->and($report['rows'][1]['debit'])->toBe('200.00')
        ->and($report['unassigned']['debit'])->toBe('50.00')
        ->and($report['totals']['debit'])->toBe('350.00')
        ->and($report['totals']['credit'])->toBe('0.00');
});

it('keeps the historical dimension snapshot after renaming the value', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $rent = Account::query()->where('store_id', $store->id)->where('code', '5102')->firstOrFail();
    $type = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $center = DimensionValue::query()->create([
        'dimension_type_id' => $type->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'OLD-CODE',
        'name' => 'نام قدیمی',
        'is_active' => true,
        'version' => 1,
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();

    app(PostingService::class)->post([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-SNAPSHOT-DIM',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند snapshot مرکز هزینه',
    ], [
        [
            'account_id' => $rent->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $type->id, 'dimension_value_id' => $center->id],
            ],
        ],
        ['account_id' => $cash->id, 'debit' => '0.00', 'credit' => '100.00'],
    ], $user);

    $center->forceFill(['code' => 'NEW-CODE', 'name' => 'نام جدید'])->save();

    $report = app(DimensionSummaryReportService::class)->report(
        $store,
        $period->starts_on->toDateString(),
        $period->ends_on->toDateString(),
        $branch->id,
        'cost_center',
    );

    expect($report['rows'][0]['code'])->toBe('OLD-CODE')
        ->and($report['rows'][0]['name'])->toBe('نام قدیمی');
});

it('excludes closing entries from dimension summaries', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $rent = Account::query()->where('store_id', $store->id)->where('code', '5102')->firstOrFail();
    $type = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $center = DimensionValue::query()->create([
        'dimension_type_id' => $type->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'CLOSING-CC',
        'name' => 'مرکز بستن',
        'is_active' => true,
        'version' => 1,
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role' => 'manager'])->save();

    $entry = app(PostingService::class)->post([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-CLOSING-CC',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند بستن',
    ], [
        [
            'account_id' => $rent->id,
            'debit' => '100.00',
            'credit' => '0.00',
            'dimensions' => [
                ['dimension_type_id' => $type->id, 'dimension_value_id' => $center->id],
            ],
        ],
        ['account_id' => $cash->id, 'debit' => '0.00', 'credit' => '100.00'],
    ], $user);

    DB::table('journal_entries')->where('id', $entry->id)->update(['entry_kind' => 'closing']);

    $report = app(DimensionSummaryReportService::class)->report(
        $store,
        $period->starts_on->toDateString(),
        $period->ends_on->toDateString(),
        $branch->id,
        'cost_center',
    );

    expect($report['rows'])->toHaveCount(0)
        ->and($report['unassigned'])->toBeNull()
        ->and($report['totals']['debit'])->toBe('0.00');
});

it('stops enforcing a dimension after the latest requirement version disables it', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period] = dimensionContext();
    $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
    $sales = Account::query()->where('store_id', $store->id)->where('code', '4101')->firstOrFail();
    $projectType = DimensionType::query()->where('code', 'project')->firstOrFail();

    AccountDimensionRequirement::query()->create([
        'account_id' => $sales->id,
        'store_id' => $store->id,
        'dimension_type_id' => $projectType->id,
        'required' => true,
        'version' => 1,
        'effective_from' => '2026-01-01',
    ]);
    AccountDimensionRequirement::query()->create([
        'account_id' => $sales->id,
        'store_id' => $store->id,
        'dimension_type_id' => $projectType->id,
        'required' => false,
        'version' => 2,
        'effective_from' => '2026-01-02',
    ]);

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-REQ-DISABLED-1',
        'entry_date' => $period->starts_on->toDateString(),
        'description' => 'سند بدون الزام تفصیلی',
    ], [
        ['account_id' => $cash->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    expect($entry->exists)->toBeTrue();
});
