<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\AccountingPeriodStatus;
use App\Enums\FiscalYearStatus;
use App\Enums\CheckStatus;
use App\Enums\CheckType;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryDocumentStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\FiscalYear;
use App\Models\AccountingPeriod;
use App\Models\Check;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Receipt;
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

    $class = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $group->id,
        'code' => '1100',
        'name' => 'دارایی جاری',
        'type' => AccountType::Asset,
        'level' => AccountLevel::ClassLevel,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);

    $account = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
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

it('captures receipt currency snapshot', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();

    $receipt = Receipt::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'receipt_number' => 'R-CUR-1',
        'receipt_date' => '2026-04-01',
        'amount' => '50.00',
        'payment_method' => PaymentMethod::Cash,
        'status' => TreasuryDocumentStatus::Pending,
    ]);

    $receipt->captureCurrencySnapshot();
    $receipt->refresh();

    expect($receipt->currency_id)->toBe((int) $store->base_currency_id)
        ->and($receipt->exchange_rate_snapshot)->toBe('1.00000000')
        ->and($receipt->original_amount)->toBe('50.0000')
        ->and($receipt->base_amount)->toBe('50.00');
});

it('captures payment currency snapshot', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();

    $payment = Payment::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'payment_number' => 'P-CUR-1',
        'payment_date' => '2026-04-01',
        'amount' => '70.00',
        'payment_method' => PaymentMethod::Cash,
        'status' => TreasuryDocumentStatus::Pending,
    ]);

    $payment->captureCurrencySnapshot();
    $payment->refresh();

    expect($payment->currency_id)->toBe((int) $store->base_currency_id)
        ->and($payment->exchange_rate_snapshot)->toBe('1.00000000')
        ->and($payment->original_amount)->toBe('70.0000')
        ->and($payment->base_amount)->toBe('70.00');
});

it('captures check currency snapshot', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();

    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'CHK-CUST-1',
        'entity_type' => 'individual',
        'name' => 'مشتری چک',
        'is_active' => true,
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'is_active' => true,
    ]);

    $check = Check::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'check_number' => 'CH-CUR-1',
        'bank_name' => 'بانک آزمایشی',
        'amount' => '75.00',
        'issue_date' => '2026-04-01',
        'due_date' => '2026-05-01',
        'type' => CheckType::Receivable,
        'status' => CheckStatus::Pending,
        'customer_id' => $customer->id,
    ]);

    $check->captureCurrencySnapshot();
    $check->refresh();

    expect($check->currency_id)->toBe((int) $store->base_currency_id)
        ->and($check->exchange_rate_snapshot)->toBe('1.00000000')
        ->and($check->original_amount)->toBe('75.0000')
        ->and($check->base_amount)->toBe('75.00');
});


it('captures the original total for a foreign currency invoice', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();
    $usd = Currency::query()->create([
        'code' => 'USD',
        'name' => 'دلار',
        'precision' => 2,
        'is_active' => true,
    ]);
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'CUR-USDto',
        'entity_type' => 'individual',
        'name' => 'مشتری ارزی',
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
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-USD-1',
        'type' => InvoiceType::Sales,
        'invoice_date' => '2026-04-01',
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000',
        'subtotal' => '1000000.00',
        'total' => '1000000.00',
    ]);

    $invoice->captureCurrencySnapshot();
    $invoice->refresh();

    expect($invoice->currency_id)->toBe($usd->id)
        ->and($invoice->exchange_rate_snapshot)->toBe('1000000.00000000')
        ->and($invoice->original_total)->toBe('1.0000')
        ->and($invoice->base_total)->toBe('1000000.00');
});


it('keeps foreign currency and original amounts on a base-amount journal entry', function () {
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
        'entry_number' => 'JE-FX-1',
        'entry_date' => '2026-04-01',
        'description' => 'سند ارزی با مبلغ پایه',
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000',
    ], [
        ['account_id' => $account->id, 'debit' => '100.00', 'credit' => '0.00'],
        ['account_id' => $account->id, 'debit' => '0.00', 'credit' => '100.00'],
    ]);

    expect($entry->currency_id)->toBe($usd->id)
        ->and($entry->exchange_rate_snapshot)->toBe('1000000.00000000')
        ->and($entry->lines->first()->debit)->toBe('100.00')
        ->and($entry->lines->first()->original_debit)->toBe('0.0001');
});


it('uses the latest market rate when capturing an invoice snapshot', function () {
    ['store' => $store, 'branch' => $branch, 'fiscalYear' => $fiscalYear] = currencySnapshotContext();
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
        'effective_at' => '2026-03-25 00:00:00',
    ]);
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'CUR-RATE-CUST',
        'entity_type' => 'individual',
        'name' => 'مشتری نرخ',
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
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-RATE-1',
        'type' => InvoiceType::Sales,
        'invoice_date' => '2026-04-01',
        'currency_id' => $usd->id,
        'exchange_rate_snapshot' => '1000000',
        'subtotal' => '900000.00',
        'total' => '900000.00',
    ]);

    $invoice->captureCurrencySnapshot();

    expect($invoice->refresh()->exchange_rate_snapshot)->toBe('900000.00000000')
        ->and($invoice->original_total)->toBe('1.0000');
});
