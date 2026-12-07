<?php

use App\Enums\AccountingPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryReversalType;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CapitalTransaction;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\TreasuryReversal;
use App\Models\TreasuryTransfer;
use App\Models\TreasuryVoucher;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AdvanceAllocationService;
use App\Services\Accounting\NettingService;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Reporting\CashFlowReportService;
use App\Services\Sales\CustomerReceiptService;
use App\Services\Sales\CustomerReceivableService;
use App\Services\Sales\SalesService;
use App\Services\Treasury\CapitalTransactionService;
use App\Services\Treasury\TreasuryReversalService;
use App\Services\Treasury\TreasuryTransferService;
use App\Services\Treasury\TreasuryVoucherService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: Branch, fiscal_year: FiscalYear, manager: User, cash: TreasuryAccount, bank: TreasuryAccount, expense: Account, capital: Account}
 */
function treasuryReversalContext(): array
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
    $cash = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'cash')
        ->where('is_active', true)
        ->firstOrFail();
    $bank = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'bank')
        ->where('is_active', true)
        ->firstOrFail();
    $account = fn (string $code): Account => Account::query()
        ->where('store_id', $store->id)
        ->where('code', $code)
        ->firstOrFail();

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
        'cash' => $cash,
        'bank' => $bank,
        'expense' => $account('5105'),
        'capital' => $account('3101'),
    ];
}

/**
 * @param  array<string, mixed>  $context
 */
function reversalTransfer(array $context, string $amount = '500.00'): TreasuryTransfer
{
    return app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        $context['cash']->id,
        $context['bank']->id,
        $amount,
        null,
        'انتقال آزمایشی',
        $context['manager'],
        (string) Str::uuid(),
    );
}

/**
 * @param  array<string, mixed>  $context
 */
function reversalVoucher(array $context, string $amount = '250.00'): TreasuryVoucher
{
    return app(TreasuryVoucherService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        'expense',
        'cash',
        $context['bank']->id,
        null,
        null,
        null,
        [[
            'account_id' => $context['expense']->id,
            'amount' => $amount,
            'tax_rate' => '0',
        ]],
        $context['manager'],
        (string) Str::uuid(),
    );
}

/**
 * @param  array<string, mixed>  $context
 */
function reversalCapital(array $context, string $amount = '900.00'): CapitalTransaction
{
    return app(CapitalTransactionService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        'contribution',
        'cash',
        $context['bank']->id,
        null,
        null,
        $amount,
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    );
}

it('reverses a transfer with a linked reversal entry and audit', function () {
    $context = treasuryReversalContext();
    $transfer = reversalTransfer($context);
    $originalEntry = $transfer->journalEntry()->firstOrFail();

    $reversal = app(TreasuryReversalService::class)->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Transfer->value,
        $transfer->id,
        'اشتباه در حساب مقصد',
        $context['manager'],
        (string) Str::uuid(),
    );

    $reversalEntry = $reversal->reversalJournalEntry()->with('lines')->firstOrFail();

    expect($reversal->document_type)->toBe(TreasuryReversalType::Transfer)
        ->and($reversal->original_journal_entry_id)->toBe($originalEntry->id)
        ->and($reversalEntry->entry_kind->value)->toBe('reversal')
        ->and($reversalEntry->reversal_of_id)->toBe($originalEntry->id)
        ->and($transfer->refresh()->status)->toBe('reversed')
        ->and($reversalEntry->lines->firstWhere('account_id', $context['cash']->gl_account_id)?->debit)
        ->toBe('500.00')
        ->and($reversalEntry->lines->firstWhere('account_id', $context['bank']->gl_account_id)?->credit)
        ->toBe('500.00');

    expect(AuditLog::query()
        ->where('auditable_type', $transfer->getMorphClass())
        ->where('auditable_id', $transfer->id)
        ->where('event', 'treasury_reversed')
        ->exists())->toBeTrue()
        ->and(AuditLog::query()
            ->where('event', 'treasury_reversed')
            ->where('auditable_id', $transfer->id)
            ->firstOrFail()
            ->new_values['reason'])->toBe('اشتباه در حساب مقصد');
});

it('keeps an internal transfer reversal out of cash flow', function () {
    $context = treasuryReversalContext();
    $transfer = reversalTransfer($context, '650.00');
    $date = $context['fiscal_year']->starts_on->toDateString();
    $report = app(CashFlowReportService::class);

    $before = $report->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
    );

    app(TreasuryReversalService::class)->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Transfer->value,
        $transfer->id,
        'ابطال انتقال داخلی',
        $context['manager'],
        (string) Str::uuid(),
    );

    $reversalLines = $transfer->journalEntry()
        ->firstOrFail()
        ->reversal()
        ->with('lines')
        ->firstOrFail()
        ->lines;
    $after = $report->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
    );

    expect($before['inflow_total'])->toBe('0.00')
        ->and($before['outflow_total'])->toBe('0.00')
        ->and($before['closing_balance'])->toBe('0.00')
        ->and($reversalLines->every(
            fn ($line): bool => $line->cashflow_category === 'internal_transfer',
        ))->toBeTrue()
        ->and($after['inflow_total'])->toBe('0.00')
        ->and($after['outflow_total'])->toBe('0.00')
        ->and($after['closing_balance'])->toBe('0.00');
});

it('reverses expense and capital documents', function () {
    $context = treasuryReversalContext();
    $voucher = reversalVoucher($context);
    $capital = reversalCapital($context);
    $service = app(TreasuryReversalService::class);

    $service->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Voucher->value,
        $voucher->id,
        'ثبت اشتباه هزینه',
        $context['manager'],
        (string) Str::uuid(),
    );
    $service->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Capital->value,
        $capital->id,
        'ثبت اشتباه سرمایه',
        $context['manager'],
        (string) Str::uuid(),
    );

    expect($voucher->refresh()->status)->toBe('reversed')
        ->and($capital->refresh()->status)->toBe('reversed')
        ->and(TreasuryReversal::query()->count())->toBe(2)
        ->and(JournalEntry::query()
            ->where('entry_kind', 'reversal')
            ->whereIn('reversal_of_id', [
                $voucher->journal_entry_id,
                $capital->journal_entry_id,
            ])
            ->count())->toBe(2);
});

it('treats a fully reversed allocation as an advance again', function () {
    $context = reversalNettingContext();
    $invoice = reversalSalesInvoice($context);
    $cash = TreasuryAccount::query()
        ->where('store_id', $context['store']->id)
        ->where('branch_id', $context['branch']->id)
        ->where('type', 'cash')
        ->where('is_active', true)
        ->firstOrFail();
    $receipt = app(CustomerReceiptService::class)->receive(
        storeId: $context['store']->id,
        branchId: $context['branch']->id,
        fiscalYearId: $context['fiscal_year']->id,
        customerId: $context['customer']->id,
        receiptDate: $context['fiscal_year']->starts_on->toDateString(),
        paymentMethod: PaymentMethod::Cash,
        allocations: [],
        approver: $context['manager'],
        idempotencyKey: 'reversal-allocation-receipt',
        treasuryAccountId: $cash->id,
        advanceAmount: '300.00',
    );
    $batch = app(AdvanceAllocationService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscal_year'],
        'customer',
        $context['party']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        [['source_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '300.00']],
        $context['manager'],
        'reversal-allocation-1',
    );

    expect($receipt->refresh()->isAdvance())->toBeFalse();

    app(TreasuryReversalService::class)->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Allocation->value,
        $batch->id,
        'ابطال تخصیص آزمایشی',
        $context['manager'],
        (string) Str::uuid(),
    );

    $receipt->refresh();

    expect($receipt->isAdvance())->toBeTrue()
        ->and($receipt->allocatedAmount())->toBe('0.00')
        ->and($receipt->unallocatedAmount())->toBe('300.00')
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Confirmed);
});

it('reverses netting and restores invoice settlement', function () {
    $context = reversalNettingContext();
    $sale = reversalSalesInvoice($context);
    $purchase = reversalPurchaseInvoice($context);
    $batch = app(NettingService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscal_year'],
        $context['party']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        [
            ['side' => 'receivable', 'invoice_id' => $sale->id, 'amount' => '300.00'],
            ['side' => 'payable', 'invoice_id' => $purchase->id, 'amount' => '300.00'],
        ],
        $context['manager'],
        (string) Str::uuid(),
    );

    expect($sale->refresh()->status)->toBe(InvoiceStatus::PartiallyPaid);

    app(TreasuryReversalService::class)->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Netting->value,
        $batch->id,
        'ابطال تهاتر آزمایشی',
        $context['manager'],
        (string) Str::uuid(),
    );

    expect($batch->refresh()->status)->toBe('reversed')
        ->and($sale->refresh()->status)->toBe(InvoiceStatus::Confirmed)
        ->and($purchase->refresh()->status)->toBe(InvoiceStatus::Confirmed)
        ->and(app(CustomerReceivableService::class)->outstandingForInvoice($sale))->toBe('440.00')
        ->and(app(SupplierPayableService::class)->outstandingForInvoice($purchase))->toBe('440.00')
        ->and(Invoice::query()
            ->whereIn('id', [$sale->id, $purchase->id])
            ->where('status', InvoiceStatus::Confirmed)
            ->count())->toBe(2);
});

it('rejects reversal when the original accounting period is closed', function () {
    $context = treasuryReversalContext();
    $transfer = reversalTransfer($context);
    $period = AccountingPeriod::query()->findOrFail($transfer->accounting_period_id);
    $period->transitionStatus(AccountingPeriodStatus::Closed);

    expect(fn () => app(TreasuryReversalService::class)->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Transfer->value,
        $transfer->id,
        'دوره بسته',
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('is idempotent and creates only one active reversal', function () {
    $context = treasuryReversalContext();
    $transfer = reversalTransfer($context);
    $service = app(TreasuryReversalService::class);
    $token = (string) Str::uuid();

    $first = $service->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Transfer->value,
        $transfer->id,
        'ابطال تکراری',
        $context['manager'],
        $token,
    );
    $second = $service->reverse(
        $context['store'],
        $context['branch'],
        TreasuryReversalType::Transfer->value,
        $transfer->id,
        'ابطال تکراری',
        $context['manager'],
        (string) Str::uuid(),
    );

    expect($second->id)->toBe($first->id)
        ->and(TreasuryReversal::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('entry_kind', 'reversal')
            ->where('reversal_of_id', $transfer->journal_entry_id)
            ->count())->toBe(1);
});

it('renders and stores reversals from the HTTP interface', function () {
    $context = treasuryReversalContext();
    $transfer = reversalTransfer($context);

    $this->actingAs($context['manager'])
        ->get(route('treasury-reversals.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Reversals')
            ->has('rows')
            ->where('branch.id', $context['branch']->id));

    $this->actingAs($context['manager'])
        ->post(route('treasury-reversals.store'), [
            'submission_token' => (string) Str::uuid(),
            'document_type' => TreasuryReversalType::Transfer->value,
            'document_id' => $transfer->id,
            'reason' => 'ابطال از رابط',
        ])
        ->assertRedirect(route('treasury-reversals.index'))
        ->assertSessionHasNoErrors();

    expect($transfer->refresh()->status)->toBe('reversed')
        ->and(TreasuryReversal::query()->count())->toBe(1);
});

it('protects reversal pages from cashiers', function () {
    $context = treasuryReversalContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('treasury-reversals.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('treasury-reversals.store'), [])
        ->assertForbidden();
});

/**
 * @return array{store: Store, branch: Branch, fiscal_year: FiscalYear, manager: User, party: Party, customer: Customer, supplier: Supplier, product: Product, warehouse: Warehouse}
 */
function reversalNettingContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'REVERSAL-NETTING-PARTY',
        'name' => 'طرف تهاتر ابطال',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'credit_limit' => 100_000_000,
    ]);
    $supplier = Supplier::query()->create(['party_id' => $party->id]);
    $product = Product::query()->create([
        'code' => 'REVERSAL-NETTING-PRODUCT',
        'name' => 'کالای تهاتر ابطال',
        'unit' => 'عدد',
        'purchase_price' => 200,
        'sale_price' => 200,
        'tax_rate' => 10,
    ]);

    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 100,
        unitCost: 200,
        movementDate: $fiscalYear->starts_on->toDateString(),
        idempotencyKey: 'reversal-netting-opening',
        movementType: InventoryMovementType::Opening,
    );

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
        'party' => $party,
        'customer' => $customer,
        'supplier' => $supplier,
        'product' => $product,
        'warehouse' => $warehouse,
    ];
}

/**
 * @param  array<string, mixed>  $context
 */
function reversalSalesInvoice(array $context): Invoice
{
    $service = app(SalesService::class);
    $invoice = $service->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscal_year']->id,
        'customer_id' => $context['customer']->id,
        'invoice_date' => $context['fiscal_year']->starts_on->toDateString(),
        'created_by' => $context['manager']->id,
    ], [[
        'product_id' => $context['product']->id,
        'quantity' => 2,
        'unit_price' => 200,
        'tax_rate' => 10,
    ]], 'reversal-netting-sale');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function reversalPurchaseInvoice(array $context): Invoice
{
    $service = app(PurchaseService::class);
    $invoice = $service->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscal_year']->id,
        'supplier_id' => $context['supplier']->id,
        'invoice_date' => $context['fiscal_year']->starts_on->toDateString(),
        'created_by' => $context['manager']->id,
    ], [[
        'product_id' => $context['product']->id,
        'quantity' => 2,
        'unit_price' => 200,
        'tax_rate' => 10,
    ]], 'reversal-netting-purchase');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}
