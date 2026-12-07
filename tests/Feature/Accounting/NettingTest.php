<?php

use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TreasuryNettingBatch;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\NettingService;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Purchasing\SupplierPayableService;
use App\Services\Sales\CustomerReceivableService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, manager: User, party: Party, customer: Customer, supplier: Supplier, product: Product}
 */
function nettingContext(): array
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
        'code' => 'NETTING-PARTY',
        'name' => 'طرف تهاتر',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'credit_limit' => 100_000_000,
    ]);
    $supplier = Supplier::query()->create(['party_id' => $party->id]);
    $product = Product::query()->create([
        'code' => 'NETTING-PRODUCT',
        'name' => 'کالای تهاتر',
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
        idempotencyKey: 'netting-opening',
        movementType: InventoryMovementType::Opening,
    );

    return compact('store', 'branch', 'warehouse', 'fiscalYear', 'manager', 'party', 'customer', 'supplier', 'product');
}

/**
 * @param  array<string, mixed>  $context
 */
function nettingSalesInvoice(array $context): Invoice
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
    ]], 'netting-sale-1');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function nettingPurchaseInvoice(array $context): Invoice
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
    ]], 'netting-purchase-1');

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

it('nets receivable and payable invoices without cash movement', function () {
    $context = nettingContext();
    $sale = nettingSalesInvoice($context);
    $purchase = nettingPurchaseInvoice($context);
    $date = $context['fiscalYear']->starts_on->toDateString();

    $batch = app(NettingService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['party']->id,
        $date,
        [
            ['side' => 'receivable', 'invoice_id' => $sale->id, 'amount' => '300'],
            ['side' => 'payable', 'invoice_id' => $purchase->id, 'amount' => '300'],
        ],
        $context['manager'],
        'netting-1',
    );

    $entry = JournalEntry::query()
        ->where('source_type', $batch->getMorphClass())
        ->where('source_id', $batch->id)
        ->with('lines.account')
        ->firstOrFail();

    expect($batch->amount)->toBe('300.00')
        ->and($batch->lines()->count())->toBe(2)
        ->and($sale->refresh()->status)->toBe(InvoiceStatus::PartiallyPaid)
        ->and($purchase->refresh()->status)->toBe(InvoiceStatus::PartiallyPaid)
        ->and($entry->lines->firstWhere('account.code', '2101')?->debit)->toBe('300.00')
        ->and($entry->lines->firstWhere('account.code', '1103')?->credit)->toBe('300.00')
        ->and(app(CustomerReceivableService::class)->outstandingForInvoice($sale->refresh()))->toBe('140.00')
        ->and(app(SupplierPayableService::class)->outstandingForInvoice($purchase->refresh()))->toBe('140.00');
});

it('fully nets invoices to paid status', function () {
    $context = nettingContext();
    $sale = nettingSalesInvoice($context);
    $purchase = nettingPurchaseInvoice($context);

    app(NettingService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['party']->id,
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['side' => 'receivable', 'invoice_id' => $sale->id, 'amount' => '440'],
            ['side' => 'payable', 'invoice_id' => $purchase->id, 'amount' => '440'],
        ],
        $context['manager'],
        'netting-full',
    );

    expect($sale->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($purchase->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(app(CustomerReceivableService::class)->outstandingForInvoice($sale))->toBe('0.00')
        ->and(app(SupplierPayableService::class)->outstandingForInvoice($purchase))->toBe('0.00');
});

it('rejects unequal netting sides', function () {
    $context = nettingContext();
    $sale = nettingSalesInvoice($context);
    $purchase = nettingPurchaseInvoice($context);

    expect(fn () => app(NettingService::class)->allocate(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['party']->id,
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['side' => 'receivable', 'invoice_id' => $sale->id, 'amount' => '300'],
            ['side' => 'payable', 'invoice_id' => $purchase->id, 'amount' => '200'],
        ],
        $context['manager'],
        'netting-unequal',
    ))->toThrow(DomainException::class);
});

it('renders and stores netting from the HTTP interface', function () {
    $context = nettingContext();
    $sale = nettingSalesInvoice($context);
    $purchase = nettingPurchaseInvoice($context);

    $this->actingAs($context['manager'])
        ->get(route('treasury-nettings.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Nettings')
            ->has('parties')
            ->has('batches'));

    $this->actingAs($context['manager'])
        ->post(route('treasury-nettings.store'), [
            'submission_token' => (string) Str::uuid(),
            'party_id' => $context['party']->id,
            'netting_date' => $context['fiscalYear']->starts_on->toDateString(),
            'lines' => [
                ['side' => 'receivable', 'invoice_id' => $sale->id, 'amount' => '100'],
                ['side' => 'payable', 'invoice_id' => $purchase->id, 'amount' => '100'],
            ],
        ])
        ->assertRedirect(route('treasury-nettings.index'));

    expect(TreasuryNettingBatch::query()->count())->toBe(1);
});
