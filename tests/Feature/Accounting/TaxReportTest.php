<?php

use App\Enums\InventoryMovementType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseReturnService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Reporting\TaxReportService;
use App\Services\Sales\SalesReturnService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, manager: User, customer: Customer, supplier: Supplier, product: Product}
 */
function taxReportContext(): array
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
    $manager->forceFill([
        'role' => UserRole::Manager,
        'email_verified_at' => now(),
    ])->save();

    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'TAX-CUSTOMER',
        'name' => 'مشتری مالیات',
        'tax_id' => '14001234567',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 100_000_000,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'TAX-SUPPLIER',
        'name' => 'تأمین‌کننده مالیات',
        'tax_id' => '14007654321',
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
    ]);
    $product = Product::query()->create([
        'code' => 'TAX-PRODUCT',
        'name' => 'کالای مالیاتی',
        'unit' => 'عدد',
        'purchase_price' => 500,
        'sale_price' => 1000,
        'tax_rate' => 10,
    ]);

    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 100,
        unitCost: 500,
        movementDate: $fiscalYear->starts_on->toDateString(),
        idempotencyKey: 'tax-report-opening',
        movementType: InventoryMovementType::Opening,
    );

    return compact('store', 'branch', 'warehouse', 'fiscalYear', 'manager', 'customer', 'supplier', 'product');
}

/**
 * @param  array<string, mixed>  $context
 */
function taxSalesInvoice(array $context, int $quantity, string $date): Invoice
{
    $service = app(SalesService::class);
    $invoice = $service->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => $date,
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $context['product']->id,
            'quantity' => $quantity,
            'unit_price' => 1000,
            'discount_amount' => 100,
            'tax_rate' => 10,
        ]],
        'tax-sale-'.Str::uuid(),
    );

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function taxPurchaseInvoice(array $context, int $quantity, string $date): Invoice
{
    $service = app(PurchaseService::class);
    $invoice = $service->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'supplier_id' => $context['supplier']->id,
            'invoice_date' => $date,
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $context['product']->id,
            'quantity' => $quantity,
            'unit_price' => 500,
            'discount_amount' => 0,
            'tax_rate' => 10,
        ]],
        'tax-purchase-'.Str::uuid(),
    );

    return $service->confirm($invoice, $context['warehouse']->id, $context['manager']);
}

it('reports sales and purchase tax with discounts and returns', function () {
    $context = taxReportContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $sale = taxSalesInvoice($context, 10, $date);
    $purchase = taxPurchaseInvoice($context, 5, $date);

    $salesReturn = app(SalesReturnService::class)->createDraft(
        $sale,
        [['invoice_item_id' => $sale->items()->firstOrFail()->id, 'quantity' => 2]],
        $date,
        $context['manager']->id,
        (string) Str::uuid(),
    );
    app(SalesReturnService::class)->confirm($salesReturn, $context['warehouse']->id, $context['manager']);

    $purchaseReturn = app(PurchaseReturnService::class)->createDraft(
        $purchase,
        [['invoice_item_id' => $purchase->items()->firstOrFail()->id, 'quantity' => 1]],
        $date,
        $context['manager']->id,
        (string) Str::uuid(),
    );
    app(PurchaseReturnService::class)->confirm($purchaseReturn, $context['warehouse']->id, $context['manager']);

    $report = app(TaxReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
    );

    expect($report['summary']['taxable_sales'])->toBe('7920.00')
        ->and($report['summary']['taxable_purchases'])->toBe('2000.00')
        ->and($report['summary']['output_tax'])->toBe('792.00')
        ->and($report['summary']['input_tax'])->toBe('200.00')
        ->and($report['summary']['net_tax'])->toBe('592.00')
        ->and($report['summary']['invoice_count'])->toBe(4)
        ->and($report['summary']['return_count'])->toBe(2)
        ->and($report['summary']['line_count'])->toBe(4)
        ->and($report['rates'][0]['tax_rate'])->toBe('10.00')
        ->and($report['rates'][0]['taxable'])->toBe('9920.00')
        ->and($report['rates'][0]['tax_amount'])->toBe('992.00');

    $saleRow = collect($report['invoices'])->firstWhere('invoice_number', $sale->invoice_number);
    $returnRow = collect($report['invoices'])->firstWhere('invoice_number', $salesReturn->invoice_number);

    expect($saleRow['discount_total'])->toBe('100.00')
        ->and($saleRow['taxable'])->toBe('9900.00')
        ->and($saleRow['tax_total'])->toBe('990.00')
        ->and($saleRow['party_tax_id'])->toBe('14001234567')
        ->and($returnRow['taxable'])->toBe('-1980.00')
        ->and($returnRow['tax_total'])->toBe('-198.00');
});

it('nets a fully returned invoice to zero tax', function () {
    $context = taxReportContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $sale = taxSalesInvoice($context, 1, $date);

    $return = app(SalesReturnService::class)->createDraft(
        $sale,
        [['invoice_item_id' => $sale->items()->firstOrFail()->id, 'quantity' => 1]],
        $date,
        $context['manager']->id,
        (string) Str::uuid(),
    );
    app(SalesReturnService::class)->confirm($return, $context['warehouse']->id, $context['manager']);

    $report = app(TaxReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
        'sales',
    );

    expect($sale->refresh()->status->value)->toBe('reversed')
        ->and($report['summary']['output_tax'])->toBe('0.00')
        ->and($report['summary']['net_tax'])->toBe('0.00')
        ->and($report['summary']['invoice_count'])->toBe(2)
        ->and($report['summary']['return_count'])->toBe(1);
});

it('exposes tax snapshot differences as adjustments', function () {
    $context = taxReportContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $sale = taxSalesInvoice($context, 1, $date);
    $item = $sale->items()->firstOrFail();

    DB::table('invoice_items')->where('id', $item->id)->update(['tax_amount' => 105]);

    $report = app(TaxReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
        'sales',
    );

    expect($report['summary']['sales_adjustments'])->toBe('15.00')
        ->and($report['lines'][0]['tax_amount'])->toBe('105.00')
        ->and($report['lines'][0]['expected_tax'])->toBe('90.00')
        ->and($report['lines'][0]['adjustment'])->toBe('15.00');
});

it('filters the tax report by direction', function () {
    $context = taxReportContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    taxSalesInvoice($context, 1, $date);
    taxPurchaseInvoice($context, 1, $date);

    $sales = app(TaxReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
        'sales',
    );
    $purchases = app(TaxReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
        'purchase',
    );

    expect($sales['summary']['invoice_count'])->toBe(1)
        ->and($sales['summary']['input_tax'])->toBe('0.00')
        ->and($purchases['summary']['invoice_count'])->toBe(1)
        ->and($purchases['summary']['output_tax'])->toBe('0.00');
});

it('renders the tax report page for authorized managers', function () {
    $context = taxReportContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    taxSalesInvoice($context, 1, $date);

    $this->actingAs($context['manager'])
        ->get(route('reports.tax', ['from' => $date, 'to' => $date]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/Tax')
            ->has('report.summary')
            ->has('report.invoices.data')
            ->has('report.lines.data'));
});
