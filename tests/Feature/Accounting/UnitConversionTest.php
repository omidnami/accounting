<?php

use App\Enums\InventoryMovementType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Inventory\InventoryService;
use App\Services\Products\ProductManagementService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Sales\SalesReturnService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Str;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, manager: User, customer: Customer, supplier: Supplier}
 */
function unitContext(): array
{
    app(AccountSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('title', '1405')
        ->first()
        ?? app(FiscalYearSetupService::class)->setupJalaliYear($store, 1405);
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'UNIT-CUSTOMER',
        'name' => 'مشتری واحد',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 100_000_000,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'UNIT-SUPPLIER',
        'name' => 'تأمین‌کننده واحد',
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
    ]);

    return compact(
        'store',
        'branch',
        'warehouse',
        'fiscalYear',
        'manager',
        'customer',
        'supplier',
    );
}

function packUnit(string $suffix): UnitOfMeasure
{
    return UnitOfMeasure::query()->create([
        'code' => 'PACK_'.$suffix,
        'name' => 'بسته '.$suffix,
        'dimension' => 'quantity',
        'precision' => 3,
        'is_active' => true,
    ]);
}

function productWithPack(string $code, UnitOfMeasure $pack, string $factor = '12'): Product
{
    $product = Product::query()->create([
        'code' => $code,
        'name' => 'کالای بسته‌ای '.$code,
        'unit' => 'عدد',
        'purchase_price' => 100_000,
        'sale_price' => 300_000,
        'tax_rate' => 0,
    ]);

    $base = UnitOfMeasure::query()->where('code', 'PCS')->firstOrFail();

    ProductUnit::query()->create([
        'product_id' => $product->id,
        'unit_of_measure_id' => $base->id,
        'is_base' => true,
        'is_purchase' => true,
        'is_sales' => true,
        'conversion_factor_to_base' => 1,
    ]);
    ProductUnit::query()->create([
        'product_id' => $product->id,
        'unit_of_measure_id' => $pack->id,
        'is_base' => false,
        'is_purchase' => true,
        'is_sales' => true,
        'conversion_factor_to_base' => $factor,
    ]);

    return $product;
}

it('receives a purchase in base quantity while keeping the document unit', function () {
    $context = unitContext();
    $pack = packUnit('PURCHASE');
    $product = productWithPack('UNIT-PURCHASE', $pack);
    $service = app(PurchaseService::class);

    $invoice = $service->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'supplier_id' => $context['supplier']->id,
            'invoice_date' => '2026-05-01',
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $product->id,
            'unit_of_measure_id' => $pack->id,
            'quantity' => 2,
            'unit_price' => 120_000,
            'tax_rate' => 0,
        ]],
    );

    $item = $invoice->items()->firstOrFail();

    expect($item->quantity)->toBe('2.000')
        ->and($item->base_quantity)->toBe('24.000')
        ->and($item->unit)->toBe($pack->name)
        ->and($item->unit_name_snapshot)->toBe($pack->name)
        ->and($item->conversion_factor_snapshot)->toBe('12.000000');

    $service->confirm($invoice, $context['warehouse']->id, $context['manager']);

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $movement = InventoryMovement::query()
        ->where('source_type', $invoice->getMorphClass())
        ->where('source_id', $invoice->id)
        ->firstOrFail();
    $item->refresh();

    expect($balance->quantity)->toBe('24.000')
        ->and($balance->inventory_value)->toBe('240000.00')
        ->and($movement->quantity)->toBe('24.000')
        ->and($movement->base_quantity)->toBe('24.000')
        ->and($movement->unit_name_snapshot)->toBe('عدد')
        ->and($item->unit_cost_snapshot)->toBe('10000.0000')
        ->and($item->total_cost_snapshot)->toBe('240000.00');
});

it('sells and returns a pack using base quantity for inventory and cost', function () {
    $context = unitContext();
    $pack = packUnit('SALES');
    $product = productWithPack('UNIT-SALES', $pack);

    app(InventoryService::class)->receive(
        warehouseId: $context['warehouse']->id,
        productId: $product->id,
        quantity: 24,
        unitCost: 10_000,
        movementDate: '2026-05-01',
        idempotencyKey: 'unit-sales-opening',
        movementType: InventoryMovementType::Opening,
    );

    $sales = app(SalesService::class);
    $invoice = $sales->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => '2026-05-02',
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $product->id,
            'unit_of_measure_id' => $pack->id,
            'quantity' => 2,
            'unit_price' => 300_000,
            'tax_rate' => 0,
        ]],
    );

    $sales->confirm($invoice, $context['warehouse']->id, $context['manager']);
    $item = $invoice->items()->firstOrFail();
    $balance = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($item->base_quantity)->toBe('24.000')
        ->and($item->total_cost_snapshot)->toBe('240000.00')
        ->and($item->unit_cost_snapshot)->toBe('10000.0000')
        ->and($balance->quantity)->toBe('0.000');

    $returns = app(SalesReturnService::class);
    $return = $returns->createDraft(
        $invoice,
        [['invoice_item_id' => $item->id, 'quantity' => '1']],
        '2026-05-03',
        $context['manager']->id,
        (string) Str::uuid(),
    );
    $returnItem = $return->items()->firstOrFail();

    expect($returnItem->base_quantity)->toBe('12.000')
        ->and($returnItem->unit_name_snapshot)->toBe($pack->name)
        ->and($returnItem->conversion_factor_snapshot)->toBe('12.000000');

    $returns->confirm($return, $context['warehouse']->id, $context['manager']);
    $balance->refresh();

    expect($balance->quantity)->toBe('12.000');
});

it('blocks changing the base unit after inventory movement', function () {
    $context = unitContext();
    $pack = packUnit('LOCK');
    $other = UnitOfMeasure::query()->create([
        'code' => 'KG_LOCK',
        'name' => 'کیلوگرم قفل',
        'dimension' => 'weight',
        'precision' => 3,
        'is_active' => true,
    ]);
    $base = UnitOfMeasure::query()->where('code', 'PCS')->firstOrFail();
    $products = app(ProductManagementService::class);

    $product = $products->create([
        'code' => 'UNIT-LOCK',
        'name' => 'کالای قفل واحد',
        'unit' => 'عدد',
        'base_unit_id' => $base->id,
        'purchase_unit_id' => $pack->id,
        'purchase_conversion_factor' => '12',
        'sales_unit_id' => $pack->id,
        'sales_conversion_factor' => '12',
        'purchase_price' => 1000,
        'sale_price' => 2000,
        'tax_rate' => 0,
        'item_type' => 'stock',
        'stock_policy' => 'simple',
        'track_batches' => false,
        'track_serials' => false,
        'is_active' => true,
        'reorder_level' => 0,
        'safety_stock' => 0,
        'reorder_quantity' => 0,
    ], $context['manager']);

    app(InventoryService::class)->receive(
        warehouseId: $context['warehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 1000,
        movementDate: '2026-05-01',
        idempotencyKey: 'unit-lock-opening',
        movementType: InventoryMovementType::Opening,
    );

    expect(fn () => $products->update($product->refresh(), [
        'version' => $product->version,
        'base_unit_id' => $other->id,
        'purchase_unit_id' => $pack->id,
        'purchase_conversion_factor' => '12',
        'sales_unit_id' => $pack->id,
        'sales_conversion_factor' => '12',
        'purchase_price' => 1000,
        'sale_price' => 2000,
        'tax_rate' => 0,
        'item_type' => 'stock',
        'stock_policy' => 'simple',
        'track_batches' => false,
        'track_serials' => false,
        'is_active' => true,
        'reorder_level' => 0,
        'safety_stock' => 0,
        'reorder_quantity' => 0,
    ], $context['manager']))->toThrow(DomainException::class);
});

it('creates and lists custom units from the settings page', function () {
    $context = unitContext();

    $this->actingAs($context['manager'])
        ->get(route('unit-settings.edit'))
        ->assertOk();

    $this->actingAs($context['manager'])
        ->post(route('unit-settings.store'), [
            'code' => 'SACK',
            'name' => 'کیسه',
            'dimension' => 'quantity',
            'precision' => 0,
        ])
        ->assertRedirect(route('unit-settings.edit'));

    expect(UnitOfMeasure::query()->where('code', 'SACK')->exists())->toBeTrue();
});

it('rejects a non-sales unit on a sales invoice', function () {
    $context = unitContext();
    $base = UnitOfMeasure::query()->where('code', 'PCS')->firstOrFail();
    $purchaseOnly = packUnit('PURCHASE_ONLY');
    $product = Product::query()->create([
        'code' => 'UNIT-RESTRICT',
        'name' => 'کالای محدودیت واحد',
        'unit' => 'عدد',
        'purchase_price' => 1000,
        'sale_price' => 2000,
        'tax_rate' => 0,
    ]);
    ProductUnit::query()->create([
        'product_id' => $product->id,
        'unit_of_measure_id' => $base->id,
        'is_base' => true,
        'is_purchase' => true,
        'is_sales' => true,
        'conversion_factor_to_base' => 1,
    ]);
    ProductUnit::query()->create([
        'product_id' => $product->id,
        'unit_of_measure_id' => $purchaseOnly->id,
        'is_base' => false,
        'is_purchase' => true,
        'is_sales' => false,
        'conversion_factor_to_base' => 12,
    ]);

    expect(fn () => app(SalesService::class)->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => '2026-05-02',
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $product->id,
            'unit_of_measure_id' => $purchaseOnly->id,
            'quantity' => 1,
            'unit_price' => 2000,
            'tax_rate' => 0,
        ]],
    ))->toThrow(DomainException::class);
});

it('stores base purchase and sales units from the product form', function () {
    $context = unitContext();
    $base = UnitOfMeasure::query()->where('code', 'PCS')->firstOrFail();
    $pack = packUnit('FORM');

    $this->actingAs($context['manager'])
        ->post(route('products.store'), [
            'code' => 'UNIT-FORM',
            'name' => 'کالای فرم واحد',
            'item_type' => 'stock',
            'base_unit_id' => $base->id,
            'purchase_unit_id' => $pack->id,
            'purchase_conversion_factor' => '12',
            'sales_unit_id' => $pack->id,
            'sales_conversion_factor' => '12',
            'purchase_price' => '1000',
            'sale_price' => '2000',
            'tax_rate' => '0',
            'reorder_level' => '0',
            'safety_stock' => '0',
            'reorder_quantity' => '0',
            'max_stock' => null,
            'stock_policy' => 'simple',
            'track_batches' => false,
            'track_serials' => false,
            'description' => null,
            'is_active' => true,
        ])
        ->assertRedirect(route('products.index'))
        ->assertSessionHasNoErrors();

    $product = Product::query()->where('code', 'UNIT-FORM')->firstOrFail();

    expect($product->unit)->toBe('عدد')
        ->and($product->units()->count())->toBe(2)
        ->and($product->units()->where('is_base', true)->firstOrFail()->unit_of_measure_id)->toBe($base->id)
        ->and($product->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->conversion_factor_to_base)->toBe('12.000000')
        ->and($product->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->is_purchase)->toBeTrue()
        ->and($product->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->is_sales)->toBeTrue();
});

it('preserves purchase and sales unit configuration on a partial product update', function () {
    $context = unitContext();
    $pack = packUnit('PARTIAL');
    $product = productWithPack('UNIT-PARTIAL', $pack);

    $updated = app(ProductManagementService::class)->update($product, [
        'version' => $product->refresh()->version,
        'purchase_price' => $product->purchase_price,
        'sale_price' => $product->sale_price,
    ], $context['manager']);

    expect($updated->units()->count())->toBe(2)
        ->and($updated->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->is_purchase)->toBeTrue()
        ->and($updated->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->is_sales)->toBeTrue()
        ->and($updated->units()->where('unit_of_measure_id', $pack->id)->firstOrFail()->conversion_factor_to_base)->toBe('12.000000');
});
