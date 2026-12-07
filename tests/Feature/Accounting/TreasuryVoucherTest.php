<?php

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryVoucher;
use App\Models\User;
use App\Services\Reporting\CashFlowReportService;
use App\Services\Treasury\TreasuryVoucherService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{
 *     store: Store, branch: Branch, fiscal_year: FiscalYear, manager: User,
 *     bank: TreasuryAccount, party: Party, expense_account: Account,
 *     income_account: Account, vat_receivable: Account, vat_payable: Account,
 *     accrued_expenses: Account, accounts_receivable: Account,
 *     cost_center: DimensionValue, profit_center: DimensionValue
 * }
 */
function treasuryVoucherContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $bank = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'bank')
        ->where('is_active', true)
        ->firstOrFail();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'VOUCHER-PARTY',
        'name' => 'طرف حساب سند',
        'is_active' => true,
    ]);
    $account = fn (string $code): Account => Account::query()
        ->where('store_id', $store->id)
        ->where('code', $code)
        ->firstOrFail();
    $costType = DimensionType::query()
        ->whereNull('store_id')
        ->where('code', 'cost_center')
        ->firstOrFail();
    $profitType = DimensionType::query()
        ->whereNull('store_id')
        ->where('code', 'profit_center')
        ->firstOrFail();
    $costCenter = DimensionValue::query()->create([
        'dimension_type_id' => $costType->id,
        'store_id' => $store->id,
        'source_kind' => 'custom',
        'code' => 'CC-VOUCHER',
        'name' => 'مرکز هزینه سند',
        'is_active' => true,
        'version' => 1,
    ]);
    $profitCenter = DimensionValue::query()->create([
        'dimension_type_id' => $profitType->id,
        'store_id' => $store->id,
        'source_kind' => 'custom',
        'code' => 'PC-VOUCHER',
        'name' => 'مرکز سود سند',
        'is_active' => true,
        'version' => 1,
    ]);

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
        'bank' => $bank,
        'party' => $party,
        'expense_account' => $account('5105'),
        'income_account' => $account('4201'),
        'vat_receivable' => $account('1106'),
        'vat_payable' => $account('2102'),
        'accrued_expenses' => $account('2104'),
        'accounts_receivable' => $account('1103'),
        'cost_center' => $costCenter,
        'profit_center' => $profitCenter,
    ];
}

/**
 * @param  array<string, mixed>  $context
 * @param  array<string, mixed>  $overrides
 * @param  array<int, array<string, mixed>>  $lines
 */
function postTreasuryVoucher(
    array $context,
    array $overrides = [],
    array $lines = [],
    ?string $token = null,
): TreasuryVoucher {
    $data = array_replace([
        'kind' => 'expense',
        'settlement_type' => 'cash',
        'treasury_account_id' => $context['bank']->id,
        'party_id' => null,
        'reference' => null,
        'description' => null,
    ], $overrides);

    return app(TreasuryVoucherService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        (string) $data['kind'],
        (string) $data['settlement_type'],
        $data['treasury_account_id'] === null ? null : (int) $data['treasury_account_id'],
        $data['party_id'] === null ? null : (int) $data['party_id'],
        $data['reference'],
        $data['description'],
        $lines === [] ? [[
            'account_id' => $context['expense_account']->id,
            'amount' => '1000.00',
            'tax_rate' => '10',
            'description' => 'هزینه آزمایشی',
            'cost_center_id' => $context['cost_center']->id,
            'profit_center_id' => $context['profit_center']->id,
        ]] : $lines,
        $context['manager'],
        $token ?? (string) Str::uuid(),
    );
}

it('posts a cash expense with VAT, centers and an audit record', function () {
    $context = treasuryVoucherContext();
    $voucher = postTreasuryVoucher($context);

    $entry = JournalEntry::query()
        ->where('source_type', $voucher->getMorphClass())
        ->where('source_id', $voucher->id)
        ->with('lines')
        ->firstOrFail();

    expect($voucher->document_number)->toStartWith('EXP-')
        ->and($voucher->subtotal)->toBe('1000.00')
        ->and($voucher->tax_total)->toBe('100.00')
        ->and($voucher->total)->toBe('1100.00')
        ->and($voucher->journal_entry_id)->toBe($entry->id)
        ->and($entry->totalDebit())->toBe('1100.00')
        ->and($entry->totalCredit())->toBe('1100.00');

    $expenseLine = $entry->lines->firstWhere('account_id', $context['expense_account']->id);
    $vatLine = $entry->lines->firstWhere('account_id', $context['vat_receivable']->id);
    $bankLine = $entry->lines->firstWhere(
        'account_id',
        $context['bank']->gl_account_id,
    );

    expect($expenseLine->debit)->toBe('1000.00')
        ->and($expenseLine->cashflow_category)->toBe('non_cash')
        ->and($expenseLine->dimensions()->count())->toBe(2)
        ->and($vatLine->debit)->toBe('100.00')
        ->and($bankLine->credit)->toBe('1100.00')
        ->and($bankLine->cashflow_category)->toBe('operating');

    expect(AuditLog::query()
        ->where('auditable_type', $voucher->getMorphClass())
        ->where('auditable_id', $voucher->id)
        ->where('event', 'posted')
        ->exists())->toBeTrue();

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('0.00')
        ->and($cashFlow['outflow_total'])->toBe('1100.00');
});

it('posts cash other income with VAT as an operating inflow', function () {
    $context = treasuryVoucherContext();
    $voucher = postTreasuryVoucher(
        $context,
        [
            'kind' => 'other_income',
            'reference' => 'OI-REF',
        ],
        [[
            'account_id' => $context['income_account']->id,
            'amount' => '500.00',
            'tax_rate' => '10',
            'description' => 'درآمد آزمایشی',
            'cost_center_id' => null,
            'profit_center_id' => $context['profit_center']->id,
        ]],
    );

    $entry = $voucher->journalEntry()->with('lines')->firstOrFail();

    expect($voucher->document_number)->toStartWith('OI-')
        ->and($voucher->total)->toBe('550.00')
        ->and($entry->lines->firstWhere('account_id', $context['bank']->gl_account_id)?->debit)
        ->toBe('550.00')
        ->and($entry->lines->firstWhere('account_id', $context['income_account']->id)?->credit)
        ->toBe('500.00')
        ->and($entry->lines->firstWhere('account_id', $context['vat_payable']->id)?->credit)
        ->toBe('50.00');

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('550.00')
        ->and($cashFlow['outflow_total'])->toBe('0.00');
});

it('posts an accrued expense without treasury movement', function () {
    $context = treasuryVoucherContext();
    $voucher = postTreasuryVoucher(
        $context,
        [
            'settlement_type' => 'accrued',
            'treasury_account_id' => null,
        ],
        [[
            'account_id' => $context['expense_account']->id,
            'amount' => '200.00',
            'tax_rate' => '0',
        ]],
    );

    $entry = $voucher->journalEntry()->with('lines')->firstOrFail();

    expect($entry->lines->firstWhere('account_id', $context['expense_account']->id)?->debit)
        ->toBe('200.00')
        ->and($entry->lines->firstWhere('account_id', $context['accrued_expenses']->id)?->credit)
        ->toBe('200.00')
        ->and($voucher->treasury_account_id)->toBeNull();

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('0.00')
        ->and($cashFlow['outflow_total'])->toBe('0.00');
});

it('posts accrued other income against a real receivable party', function () {
    $context = treasuryVoucherContext();
    $voucher = postTreasuryVoucher(
        $context,
        [
            'kind' => 'other_income',
            'settlement_type' => 'accrued',
            'treasury_account_id' => null,
            'party_id' => $context['party']->id,
        ],
        [[
            'account_id' => $context['income_account']->id,
            'amount' => '300.00',
            'tax_rate' => '0',
        ]],
    );

    $entry = $voucher->journalEntry()->with('lines')->firstOrFail();
    $receivable = $entry->lines->firstWhere(
        'account_id',
        $context['accounts_receivable']->id,
    );

    expect($receivable?->debit)->toBe('300.00')
        ->and($receivable?->party_id)->toBe($context['party']->id)
        ->and($entry->lines->firstWhere('account_id', $context['income_account']->id)?->credit)
        ->toBe('300.00');
});

it('rejects a line account with the wrong nature', function () {
    $context = treasuryVoucherContext();

    expect(fn () => postTreasuryVoucher(
        $context,
        [],
        [[
            'account_id' => $context['income_account']->id,
            'amount' => '100.00',
            'tax_rate' => '0',
        ]],
    ))->toThrow(DomainException::class);
});

it('rejects cash vouchers without a treasury account', function () {
    $context = treasuryVoucherContext();

    expect(fn () => postTreasuryVoucher($context, [
        'treasury_account_id' => null,
    ]))->toThrow(DomainException::class);
});

it('rejects accrued other income without a party', function () {
    $context = treasuryVoucherContext();

    expect(fn () => postTreasuryVoucher(
        $context,
        [
            'kind' => 'other_income',
            'settlement_type' => 'accrued',
            'treasury_account_id' => null,
        ],
        [[
            'account_id' => $context['income_account']->id,
            'amount' => '100.00',
            'tax_rate' => '0',
        ]],
    ))->toThrow(DomainException::class);
});

it('rejects a center value from the wrong dimension type', function () {
    $context = treasuryVoucherContext();

    expect(fn () => postTreasuryVoucher(
        $context,
        [],
        [[
            'account_id' => $context['expense_account']->id,
            'amount' => '100.00',
            'tax_rate' => '0',
            'cost_center_id' => $context['profit_center']->id,
        ]],
    ))->toThrow(DomainException::class);
});

it('is idempotent for the same voucher token', function () {
    $context = treasuryVoucherContext();
    $token = (string) Str::uuid();
    $first = postTreasuryVoucher($context, [], [], $token);
    $second = postTreasuryVoucher($context, [], [], $token);

    expect($second->id)->toBe($first->id)
        ->and(TreasuryVoucher::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('source_type', $first->getMorphClass())
            ->where('source_id', $first->id)
            ->count())->toBe(1);
});

it('does not allow editing or deleting a voucher document', function () {
    $context = treasuryVoucherContext();
    $voucher = postTreasuryVoucher($context);

    expect(fn () => $voucher->update(['description' => 'تغییر']))
        ->toThrow(DomainException::class)
        ->and(fn () => $voucher->delete())
        ->toThrow(DomainException::class);
});

it('renders and stores vouchers from the HTTP interface', function () {
    $context = treasuryVoucherContext();

    $this->actingAs($context['manager'])
        ->get(route('treasury-vouchers.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Vouchers')
            ->has('expense_accounts')
            ->has('income_accounts')
            ->has('cost_centers')
            ->has('vouchers'));

    $this->actingAs($context['manager'])
        ->post(route('treasury-vouchers.store'), [
            'submission_token' => (string) Str::uuid(),
            'voucher_date' => $context['fiscal_year']->starts_on->toDateString(),
            'kind' => 'expense',
            'settlement_type' => 'cash',
            'treasury_account_id' => $context['bank']->id,
            'reference' => 'HTTP-VOUCHER',
            'description' => 'سند از رابط',
            'lines' => [[
                'account_id' => $context['expense_account']->id,
                'amount' => '150.00',
                'tax_rate' => '0',
                'cost_center_id' => $context['cost_center']->id,
            ]],
        ])
        ->assertRedirect(route('treasury-vouchers.index'))
        ->assertSessionHasNoErrors();

    expect(TreasuryVoucher::query()->count())->toBe(1)
        ->and(TreasuryVoucher::query()->firstOrFail()->reference)->toBe('HTTP-VOUCHER');
});

it('protects voucher pages from cashiers', function () {
    $context = treasuryVoucherContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('treasury-vouchers.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('treasury-vouchers.store'), [])
        ->assertForbidden();
});
