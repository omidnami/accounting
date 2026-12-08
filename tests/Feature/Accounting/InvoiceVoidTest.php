<?php

use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\Invoice;
use App\Models\InvoiceVoid;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\InvoiceVoidService;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Sales\CustomerReceiptService;
use App\Services\Sales\CustomerReceivableService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscal_year: FiscalYear, manager: User, customer: Customer, supplier: Supplier, customer_party: Party, supplier_party: Party, sales_product: Product, purchase_product: Product}
 */
function invoiceVoidContext(): array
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
        'code' => 'VOID-CUSTOMER',
        'name' => 'مشتری ابطال',
        'is_active' => true,
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 10_000_000,
        'is_active' => true,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'VOID-SUPPLIER',
        'name' => 'تأمین‌کننده ابطال',
        'is_active' => true,
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
        'is_active' => true,
    ]);
    $salesProduct = Product::query()->create([
        'code' => 'VOID-SALES-PRODUCT',
        'name' => 'کالای فروش ابطال',
        'unit' => 'عدد',
        'purchase_price' => 100,
        'sale_price' => 200,
        'tax_rate' => 10,
    ]);
    $purchaseProduct = Product::query()->create([
        'code' => 'VOID-PURCHASE-PRODUCT',
        'name' => 'کالای خرید ابطال',
        'unit' => 'عدد',
        'purchase_price' => 100,
        'sale_price' => 200,
        'tax_rate' => 10,
    ]);

    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $salesProduct->id,
        quantity: 10,
        unitCost: 100,
        movementDate: $fiscalYear->starts_on->toDateString(),
        idempotencyKey: 'invoice-void-opening',
        movementType: InventoryMovementType::Opening,
    );

    return compact(
        'store',
        'branch',
        'warehouse',
        'fiscalYear',
        'manager',
        'customer',
        'supplier',
        'customerParty',
        'supplierParty',
        'salesProduct',
        'purchaseProduct',
    );
}

/**
 * @param  array<string, mixed>  $context
 */
function voidSalesInvoice(array $context): Invoice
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
        'product_id' => $context['salesProduct']->id,
        'quantity' => 2,
        'unit_price' => 200,
        'tax_rate' => 10,
    ]], 'void-sale-draft');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function voidPurchaseInvoice(array $context): Invoice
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
        'product_id' => $context['purchaseProduct']->id,
        'quantity' => 3,
        'unit_price' => 100,
        'tax_rate' => 10,
    ]], 'void-purchase-draft');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

it('voids a confirmed sales invoice and restores inventory and settlement', function () {
    $context = invoiceVoidContext();
    $invoice = voidSalesInvoice($context);
    $original = JournalEntry::query()
        ->where('source_type', $invoice->getMorphClass())
        ->where('source_id', $invoice->id)
        ->firstOrFail();

    $void = app(InvoiceVoidService::class)->void(
        $invoice,
        'ابطال آزمایشی فروش',
        $context['manager'],
        (string) Str::uuid(),
    );

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['salesProduct']->id)
        ->firstOrFail();
    $reversal = $void->reversalJournalEntry()->firstOrFail();

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Reversed)
        ->and($void->original_journal_entry_id)->toBe($original->id)
        ->and($reversal->reversal_of_id)->toBe($original->id)
        ->and($invoice->voidRecord()->exists())->toBeTrue()
        ->and($balance->quantity)->toBe('10.000')
        ->and(app(CustomerReceivableService::class)->outstandingForInvoice($invoice->refresh()))->toBe('0.00');
});

it('voids a confirmed purchase invoice and removes the received inventory', function () {
    $context = invoiceVoidContext();
    $invoice = voidPurchaseInvoice($context);
    $before = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['purchaseProduct']->id)
        ->firstOrFail()
        ->quantity;

    app(InvoiceVoidService::class)->void(
        $invoice,
        'ابطال آزمایشی خرید',
        $context['manager'],
        (string) Str::uuid(),
    );

    $after = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['purchaseProduct']->id)
        ->firstOrFail();

    expect($before)->toBe('3.000')
        ->and($after->quantity)->toBe('0.000')
        ->and($after->inventory_value)->toBe('0.00')
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Reversed)
        ->and(app(SupplierPayableService::class)->outstandingForInvoice($invoice->refresh()))->toBe('0.00');
});

it('rejects voiding an invoice with an active receipt allocation', function () {
    $context = invoiceVoidContext();
    $invoice = voidSalesInvoice($context);
    $cash = TreasuryAccount::query()
        ->where('store_id', $context['store']->id)
        ->where('branch_id', $context['branch']->id)
        ->where('type', 'cash')
        ->firstOrFail();

    app(CustomerReceiptService::class)->receive(
        storeId: $context['store']->id,
        branchId: $context['branch']->id,
        fiscalYearId: $context['fiscalYear']->id,
        customerId: $context['customer']->id,
        receiptDate: $context['fiscalYear']->starts_on->toDateString(),
        paymentMethod: PaymentMethod::Cash,
        allocations: [['invoice_id' => $invoice->id, 'amount' => '100.00']],
        approver: $context['manager'],
        idempotencyKey: 'void-receipt-allocation',
        treasuryAccountId: $cash->id,
    );

    expect(fn () => app(InvoiceVoidService::class)->void(
        $invoice,
        'ابطال با دریافت فعال',
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);

    expect($invoice->refresh()->status)->not->toBe(InvoiceStatus::Reversed);
});

it('is idempotent for the same invoice void', function () {
    $context = invoiceVoidContext();
    $invoice = voidSalesInvoice($context);
    $token = (string) Str::uuid();
    $first = app(InvoiceVoidService::class)->void(
        $invoice,
        'ابطال تکرارپذیر',
        $context['manager'],
        $token,
    );
    $second = app(InvoiceVoidService::class)->void(
        $invoice->refresh(),
        'ابطال تکرارپذیر',
        $context['manager'],
        (string) Str::uuid(),
    );

    expect($second->id)->toBe($first->id)
        ->and(InvoiceVoid::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('entry_kind', 'reversal')
            ->where('reversal_of_id', $first->original_journal_entry_id)
            ->count())->toBe(1);
});

it('renders the void action and voids a sales invoice from HTTP', function () {
    $context = invoiceVoidContext();
    $invoice = voidSalesInvoice($context);

    $this->actingAs($context['manager'])
        ->get(route('sales.show', $invoice))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('sales/Show')
            ->where('can_void', true));

    $this->actingAs($context['manager'])
        ->post(route('invoices.void', $invoice), ['reason' => 'ابطال از رابط'])
        ->assertRedirect(route('sales.show', $invoice))
        ->assertSessionHasNoErrors();

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Reversed);
});

it('protects invoice voiding from cashiers', function () {
    $context = invoiceVoidContext();
    $invoice = voidSalesInvoice($context);
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->post(route('invoices.void', $invoice), ['reason' => 'تلاش غیرمجاز'])
        ->assertForbidden();

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Confirmed);
});
