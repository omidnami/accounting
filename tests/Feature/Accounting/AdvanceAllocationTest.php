<?php

use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Receipt;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryAllocationBatch;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AdvanceAllocationService;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Purchasing\SupplierPaymentService;
use App\Services\Sales\CustomerReceiptService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, manager: User, customer: Customer, customerParty: Party, supplier: Supplier, supplierParty: Party, product: Product}
 */
function allocationContext(): array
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

    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'ALLOC-CUSTOMER',
        'name' => 'مشتری تخصیص',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 100_000_000,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'ALLOC-SUPPLIER',
        'name' => 'تأمین‌کننده تخصیص',
    ]);
    $supplier = Supplier::query()->create(['party_id' => $supplierParty->id]);
    $product = Product::query()->create([
        'code' => 'ALLOC-PRODUCT',
        'name' => 'کالای تخصیص',
        'unit' => 'عدد',
        'purchase_price' => 100,
        'sale_price' => 200,
        'tax_rate' => 10,
    ]);

    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 100,
        unitCost: 100,
        movementDate: $fiscalYear->starts_on->toDateString(),
        idempotencyKey: 'allocation-opening',
        movementType: InventoryMovementType::Opening,
    );

    return compact('store', 'branch', 'warehouse', 'fiscalYear', 'manager', 'customer', 'customerParty', 'supplier', 'supplierParty', 'product');
}

/**
 * @param  array<string, mixed>  $context
 */
function allocationSalesInvoice(array $context, string $suffix = '1'): Invoice
{
    $service = app(SalesService::class);
    $invoice = $service->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscalYear']->id,
        'customer_id' => $context['customer']->id,
        'invoice_date' => $context['fiscalYear']->starts_on->toDateString(),
        'created_by' => $context['manager']->id,
    ], [[
        'product_id' => $context['product']->id,
        'quantity' => 2,
        'unit_price' => 200,
        'tax_rate' => 10,
    ]], 'allocation-sale-'.$suffix);

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function allocationPurchaseInvoice(array $context): Invoice
{
    $service = app(PurchaseService::class);
    $invoice = $service->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscalYear']->id,
        'supplier_id' => $context['supplier']->id,
        'invoice_date' => $context['fiscalYear']->starts_on->toDateString(),
        'created_by' => $context['manager']->id,
    ], [[
        'product_id' => $context['product']->id,
        'quantity' => 2,
        'unit_price' => 200,
        'tax_rate' => 10,
    ]], 'allocation-purchase-1');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function allocationReceipt(array $context, string $amount, string $suffix = '1'): Receipt
{
    return app(CustomerReceiptService::class)->receive(
        storeId: $context['store']->id,
        branchId: $context['branch']->id,
        fiscalYearId: $context['fiscalYear']->id,
        customerId: $context['customer']->id,
        receiptDate: $context['fiscalYear']->starts_on->toDateString(),
        paymentMethod: PaymentMethod::Cash,
        allocations: [],
        approver: $context['manager'],
        idempotencyKey: 'allocation-receipt-'.$suffix,
        advanceAmount: $amount,
    );
}

/**
 * @param  array<string, mixed>  $context
 */
function allocationPayment(array $context, string $amount): Payment
{
    return app(SupplierPaymentService::class)->pay(
        storeId: $context['store']->id,
        branchId: $context['branch']->id,
        fiscalYearId: $context['fiscalYear']->id,
        supplierId: $context['supplier']->id,
        paymentDate: $context['fiscalYear']->starts_on->toDateString(),
        paymentMethod: PaymentMethod::Cash,
        allocations: [],
        approver: $context['manager'],
        idempotencyKey: 'allocation-payment-1',
        advanceAmount: $amount,
    );
}

it('allocates multiple customer advances to multiple invoices in one batch', function () {
    $context = allocationContext();
    $invoiceOne = allocationSalesInvoice($context, '1');
    $invoiceTwo = allocationSalesInvoice($context, '2');
    $receiptOne = allocationReceipt($context, '300', '1');
    $receiptTwo = allocationReceipt($context, '300', '2');

    $batch = app(AdvanceAllocationService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        'customer',
        $context['customerParty']->id,
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['source_id' => $receiptOne->id, 'invoice_id' => $invoiceOne->id, 'amount' => '300'],
            ['source_id' => $receiptTwo->id, 'invoice_id' => $invoiceTwo->id, 'amount' => '300'],
        ],
        $context['manager'],
        'allocation-customer-1',
    );

    $entry = JournalEntry::query()
        ->where('source_type', $batch->getMorphClass())
        ->where('source_id', $batch->id)
        ->with('lines.account')
        ->firstOrFail();

    expect($batch->amount)->toBe('600.00')
        ->and($batch->lines()->count())->toBe(2)
        ->and($receiptOne->refresh()->unallocatedAmount())->toBe('0.00')
        ->and($receiptTwo->refresh()->unallocatedAmount())->toBe('0.00')
        ->and($invoiceOne->refresh()->status)->toBe(InvoiceStatus::PartiallyPaid)
        ->and($invoiceTwo->refresh()->status)->toBe(InvoiceStatus::PartiallyPaid)
        ->and($entry->lines->firstWhere('account.code', '2105')?->debit)->toBe('600.00')
        ->and($entry->lines->firstWhere('account.code', '1103')?->credit)->toBe('600.00');
});

it('allocates a supplier advance to a purchase invoice', function () {
    $context = allocationContext();
    $invoice = allocationPurchaseInvoice($context);
    $payment = allocationPayment($context, '250');

    $batch = app(AdvanceAllocationService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        'supplier',
        $context['supplierParty']->id,
        $context['fiscalYear']->starts_on->toDateString(),
        [['source_id' => $payment->id, 'invoice_id' => $invoice->id, 'amount' => '250']],
        $context['manager'],
        'allocation-supplier-1',
    );

    $entry = JournalEntry::query()
        ->where('source_type', $batch->getMorphClass())
        ->where('source_id', $batch->id)
        ->with('lines.account')
        ->firstOrFail();

    expect($batch->amount)->toBe('250.00')
        ->and($payment->refresh()->unallocatedAmount())->toBe('0.00')
        ->and($entry->lines->firstWhere('account.code', '2101')?->debit)->toBe('250.00')
        ->and($entry->lines->firstWhere('account.code', '1108')?->credit)->toBe('250.00');
});

it('rejects allocation beyond the advance or invoice balance', function () {
    $context = allocationContext();
    $invoice = allocationSalesInvoice($context);
    $receipt = allocationReceipt($context, '100');
    $service = app(AdvanceAllocationService::class);
    $date = $context['fiscalYear']->starts_on->toDateString();

    expect(fn () => $service->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        'customer',
        $context['customerParty']->id,
        $date,
        [['source_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '150']],
        $context['manager'],
        'allocation-over-source',
    ))->toThrow(DomainException::class);

    $bigReceipt = allocationReceipt($context, '1000', 'big');

    expect(fn () => $service->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        'customer',
        $context['customerParty']->id,
        $date,
        [['source_id' => $bigReceipt->id, 'invoice_id' => $invoice->id, 'amount' => '1000']],
        $context['manager'],
        'allocation-over-invoice',
    ))->toThrow(DomainException::class);
});

it('renders the allocation page for authorized managers', function () {
    $context = allocationContext();

    $this->actingAs($context['manager'])
        ->get(route('treasury-allocations.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Allocations')
            ->has('customers')
            ->has('suppliers')
            ->has('batches'));
});

it('stores an allocation from the HTTP form', function () {
    $context = allocationContext();
    $invoice = allocationSalesInvoice($context);
    $receipt = allocationReceipt($context, '200');

    $this->actingAs($context['manager'])
        ->post(route('treasury-allocations.store'), [
            'submission_token' => (string) Str::uuid(),
            'direction' => 'customer',
            'party_id' => $context['customerParty']->id,
            'allocation_date' => $context['fiscalYear']->starts_on->toDateString(),
            'lines' => [[
                'source_id' => $receipt->id,
                'invoice_id' => $invoice->id,
                'amount' => '200',
            ]],
        ])
        ->assertRedirect(route('treasury-allocations.index'));

    expect(TreasuryAllocationBatch::query()->count())->toBe(1);
});
