<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\AccountingPeriodStatus;
use App\Enums\FiscalYearStatus;
use App\Enums\InvoiceType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\AccountingPeriod;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Store;
use App\Services\Accounting\PostingService;
use Carbon\CarbonImmutable;

/**
 * @return array{store: Store, branch: Branch, fiscalYear: FiscalYear, period: AccountingPeriod, account: Account}
 */
function currencySnapshotContext(): array
{
    $store = Store::query()->create([
        'code' => 'CUR-001',
        'name' => 'فروشگاه ارزی',
        'currency' => 'IRR',
        'base_currency_id' => Currency::query()->where('code', 'IRR')->value('id'),
    ]);

    $branch = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'BR-001',
        'name' => 'شعبه اصلی',
        'is_default' => true,
    ]);

    $fiscalYear = FiscalYear::query()->create([
        'store_id' => $store->id,
        'title' => '1405',
        'starts_on' => '2026-03-21',
        'ends_on' => '2027-03-20',
        'status' => FiscalYearStatus::Open,
        'is_current' => true,
    ]);

    $period = AccountingPeriod::query()->create([
        'store_id' => $store->id,
        'fiscal_year_id' => $fiscalYear->id,
        'name' => 'فروردین',
        'period_number' => 1,
        'starts_on' => '2026-03-21',
        'ends_on' => '2026-04-20',
        'status' => AccountingPeriodStatus::Open,
    ]);

    $group = Account::query()->create([
        'store_id' => $store->id,
        'code' => '1000',
        'name' => 'دارایی‌ها',
        'type' => AccountType::Asset,
        'level' => AccountLevel::General,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);

    $account = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $group->id,
        'code' => '1101',
        'name' => 'صندوق',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);

    return compact('store', 'branch', 'fiscalYear', 'period', 'account');
}

it('captures invoice currency snapshot on the base currency', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();

    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'CUST-1',
        'entity_type' => 'individual',
        'name' => 'مشتری آزمایشی',
        'is_active' => true,
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'is_active' => true,
    ]);

    $invoice = Invoice::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_number' => 'INV-CUR-1',
        'type' => InvoiceType::Sales,
        'customer_id' => $customer->id,
        'invoice_date' => '2026-04-01',
        'subtotal' => '123.45',
        'total' => '123.45',
    ]);

    $invoice->captureCurrencySnapshot();
    $invoice->refresh();

    expect($invoice->currency_id)->toBe((int) $store->base_currency_id)
        ->and($invoice->exchange_rate_snapshot)->toBe('1.00000000')
        ->and($invoice->original_total)->toBe('123.4500')
        ->and($invoice->base_total)->toBe('123.45');
});

it('sets journal header currency and original line amounts', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period, 'account' => $account] = currencySnapshotContext();

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-CUR-1',
        'entry_date' => '2026-04-01',
        'description' => 'سند آزمایشی ارز',
    ], [
        ['account_id' => $account->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $account->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    expect($entry->currency_id)->toBe((int) $store->base_currency_id)
        ->and($entry->exchange_rate_snapshot)->toBe('1.00000000')
        ->and($entry->lines->first()->original_debit)->toBe('100.0000')
        ->and($entry->lines->first()->original_credit)->toBe('0.0000');
});

it('converts original journal amounts when a foreign rate is provided', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear, 'period' => $period, 'account' => $account] = currencySnapshotContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);

    $entry = app(PostingService::class)->createDraft([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'JE-USD-1',
        'entry_date' => '2026-04-01',
        'description' => 'سند ارزی',
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000',
    ], [
        ['account_id' => $account->id, 'debit' => '0.00', 'credit' => '0.00', 'original_debit' => '1', 'original_credit' => '0'],
        ['account_id' => $account->id, 'debit' => '0.00', 'credit' => '0.00', 'original_debit' => '0', 'original_credit' => '1'],
    ]);

    expect($entry->currency_id)->toBe($usd->id)
        ->and($entry->exchange_rate_snapshot)->toBe('1000000.00000000')
        ->and($entry->lines->first()->debit)->toBe('1000000.00')
        ->and($entry->lines->first()->original_debit)->toBe('1.0000')
        ->and($entry->lines->last()->credit)->toBe('1000000.00');
});
