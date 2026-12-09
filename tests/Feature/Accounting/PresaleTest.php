<?php

use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Inventory\InventoryService;
use App\Services\Invoices\InvoiceDeletionService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountSeeder;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, customer: Customer, product: Product, service: Product, supplier: Supplier, manager: User}
 */
function presaleContext(bool $allowPresale = true, int $stock = 2): array
{
    app(AccountSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $warehouse = Warehouse::query()
        ->where('branch_id', $branch->id)
        ->where('is_default', true)
        ->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('title', '1405')
        ->first()
        ?? app(FiscalYearSetupService::class)->setupJalaliYear($store, 1405);

    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'PRESALE-CUSTOMER',
        'name' => 'مشتری پیش‌فروش',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 10_000_000,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'PRESALE-SUPPLIER',
        'name' => 'تأمین‌کنندهٔ پیش‌فروش',
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
        'is_active' => true,
    ]);
    $product = Product::query()->create([
        'code' => 'PRESALE-P-001',
        'name' => 'کالای پیش‌فروش',
        'purchase_price' => 100,
        'sale_price' => 200,
        'tax_rate' => 0,
    ]);
    $service = Product::query()->create([
        'code' => 'PRESALE-S-001',
        'name' => 'خدمت پیش‌فروش',
        'item_type' => 'service',
        'purchase_price' => 0,
        'sale_price' => 200,
        'tax_rate' => 0,
    ]);
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    $branch->update([
        'allow_presale' => $allowPresale,
        'default_supplier_id' => $supplier->id,
    ]);

    if ($stock > 0) {
        app(InventoryService::class)->receive(
            warehouseId: $warehouse->id,
            productId: $product->id,
            quantity: $stock,
            unitCost: 100,
            movementDate: '2026-05-01',
            idempotencyKey: 'presale-opening-stock',
            movementType: InventoryMovementType::Opening,
        );
    }

    return compact(
        'store',
        'branch',
        'warehouse',
        'fiscalYear',
        'customer',
        'product',
        'service',
        'supplier',
        'manager',
    );
}

/**
 * @param  array<string, mixed>  $context
 * @param  array<int, array<string, mixed>>  $items
 */
function createPresaleDraft(array $context, array $items, string $date = '2026-05-02'): Invoice
{
    return app(SalesService::class)->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => $date,
            'warehouse_id' => $context['warehouse']->id,
            'created_by' => $context['manager']->id,
        ],
        $items,
    );
}

it('creates a supply draft and reserves the full shortage when presale is enabled', function () {
    $context = presaleContext(stock: 2);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $reservation = InventoryReservation::query()->firstOrFail();
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    expect($sales->status)->toBe(InvoiceStatus::Draft)
        ->and($reservation->quantity)->toBe('5.000')
        ->and($reservation->status)->toBe(InventoryReservationStatus::Active)
        ->and($supply->type)->toBe(InvoiceType::Purchase)
        ->and($supply->is_supply_draft)->toBeTrue()
        ->and($supply->status)->toBe(InvoiceStatus::Draft)
        ->and($supply->supplier_id)->toBe($context['supplier']->id)
        ->and($supply->items()->first()->quantity)->toBe('3.000')
        ->and($supply->items()->first()->unit_price)->toBe('100.00')
        ->and(InventoryBalance::query()->where('product_id', $context['product']->id)->value('quantity'))->toBe('2.000');
});

it('updates the reservation and supply draft when the sales draft is edited', function () {
    $context = presaleContext(stock: 2);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    app(SalesService::class)->updateDraft(
        $sales,
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => '2026-05-02',
            'warehouse_id' => $context['warehouse']->id,
            'created_by' => $context['manager']->id,
        ],
        [[
            'product_id' => $context['product']->id,
            'quantity' => 7,
            'unit_price' => 200,
        ]],
    );

    expect((float) InventoryReservation::query()
        ->where('status', InventoryReservationStatus::Active)
        ->sum('quantity'))->toBe(7.0)
        ->and($supply->refresh()->items()->first()->quantity)->toBe('5.000');
});

it('confirms the supplied order from physical stock and leaves the other order reserved', function () {
    $context = presaleContext(stock: 2);
    $ali = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $maryam = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]], '2026-05-03');
    $aliSupply = Invoice::query()->where('supply_for_invoice_id', $ali->id)->firstOrFail();
    $maryamSupply = Invoice::query()->where('supply_for_invoice_id', $maryam->id)->firstOrFail();
    $salesService = app(SalesService::class);

    expect(fn () => $salesService->confirm($ali, $context['warehouse']->id, $context['manager']))
        ->toThrow(DomainException::class, 'لطفاً کالا را تأمین کنید');

    app(InventoryService::class)->receive(
        warehouseId: $context['warehouse']->id,
        productId: $context['product']->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-05-02',
        idempotencyKey: 'presale-external-supply-for-ali',
        movementType: InventoryMovementType::Purchase,
    );

    $confirmedAli = $salesService->confirm($ali, $context['warehouse']->id, $context['manager']);
    $aliReservation = InventoryReservation::query()
        ->where('source_id', $ali->id)
        ->firstOrFail();
    $maryamReservation = InventoryReservation::query()
        ->where('source_id', $maryam->id)
        ->firstOrFail();

    expect($confirmedAli->status)->toBe(InvoiceStatus::Confirmed)
        ->and(InventoryBalance::query()->where('product_id', $context['product']->id)->value('quantity'))->toBe('2.000')
        ->and($aliReservation->status)->toBe(InventoryReservationStatus::Consumed)
        ->and($maryamReservation->status)->toBe(InventoryReservationStatus::Active)
        ->and($aliSupply->refresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($maryamSupply->refresh()->status)->toBe(InvoiceStatus::Draft);

    app(InvoiceDeletionService::class)->deleteDraft(
        $aliSupply,
        InvoiceType::Purchase,
        $context['store']->id,
        $context['branch']->id,
    );

    expect(Invoice::query()->whereKey($aliSupply->id)->exists())->toBeFalse()
        ->and($maryamReservation->refresh()->status)->toBe(InventoryReservationStatus::Active);

    expect(fn () => $salesService->confirm($maryam, $context['warehouse']->id, $context['manager']))
        ->toThrow(DomainException::class, 'لطفاً کالا را تأمین کنید');

    app(InventoryService::class)->receive(
        warehouseId: $context['warehouse']->id,
        productId: $context['product']->id,
        quantity: 3,
        unitCost: 100,
        movementDate: '2026-05-03',
        idempotencyKey: 'presale-external-supply-for-maryam',
        movementType: InventoryMovementType::Purchase,
    );

    $confirmedMaryam = $salesService->confirm($maryam, $context['warehouse']->id, $context['manager']);

    expect($confirmedMaryam->status)->toBe(InvoiceStatus::Confirmed)
        ->and(InventoryBalance::query()->where('product_id', $context['product']->id)->value('quantity'))->toBe('0.000')
        ->and($maryamReservation->refresh()->status)->toBe(InventoryReservationStatus::Consumed);
});

it('confirms from any warehouse of the branch that holds the physical stock', function () {
    $context = presaleContext(stock: 0);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $secondWarehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'SECOND',
        'name' => 'انبار تأمین',
        'is_default' => false,
        'is_active' => true,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $secondWarehouse->id,
        productId: $context['product']->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-05-02',
        idempotencyKey: 'presale-second-warehouse-stock',
        movementType: InventoryMovementType::Purchase,
    );

    $confirmed = app(SalesService::class)->confirm(
        $sales,
        $secondWarehouse->id,
        $context['manager'],
    );

    expect($confirmed->status)->toBe(InvoiceStatus::Confirmed)
        ->and($confirmed->warehouse_id)->toBe($secondWarehouse->id)
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $secondWarehouse->id)
            ->where('product_id', $context['product']->id)
            ->value('quantity'))->toBe('0.000');
});

it('uses the first active supplier when the branch has no default supplier', function () {
    $context = presaleContext(stock: 2);
    $context['branch']->update(['default_supplier_id' => null]);

    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    expect($supply->supplier_id)->toBe($context['supplier']->id);
});

it('records audit events for supply draft creation and deletion', function () {
    $context = presaleContext(stock: 2);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    expect(AuditLog::query()
        ->where('event', 'supply_draft_created')
        ->where('auditable_id', $supply->id)
        ->exists())->toBeTrue();

    app(InvoiceDeletionService::class)->deleteDraft(
        $supply,
        InvoiceType::Purchase,
        $context['store']->id,
        $context['branch']->id,
    );

    expect(AuditLog::query()
        ->where('event', 'supply_draft_deleted')
        ->where('auditable_id', $supply->id)
        ->exists())->toBeTrue();
});

it('blocks deleting a sales draft after its supply purchase is confirmed', function () {
    $context = presaleContext(stock: 2);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    app(PurchaseService::class)->confirm($supply, $context['warehouse']->id, $context['manager']);

    expect(fn () => app(InvoiceDeletionService::class)->deleteDraft(
        $sales,
        InvoiceType::Sales,
        $context['store']->id,
        $context['branch']->id,
    ))->toThrow(DomainException::class, 'خرید تأمین قطعی');

    expect(Invoice::query()->whereKey($sales->id)->exists())->toBeTrue()
        ->and($supply->refresh()->supply_for_invoice_id)->toBe($sales->id);
});

it('rejects a shortage sale when presale is disabled', function () {
    $context = presaleContext(allowPresale: false, stock: 2);

    expect(fn () => createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]))->toThrow(DomainException::class, 'فروش قبل از تأمین');
});

it('allows service items without stock when presale is disabled', function () {
    $context = presaleContext(allowPresale: false, stock: 0);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['service']->id,
        'quantity' => 3,
        'unit_price' => 200,
    ]]);

    expect($sales->status)->toBe(InvoiceStatus::Draft)
        ->and(InventoryReservation::query()->count())->toBe(0)
        ->and(Invoice::query()->where('is_supply_draft', true)->exists())->toBeFalse();
});

it('deletes the draft supply and releases the reservation when the sales draft is deleted', function () {
    $context = presaleContext(stock: 2);
    $sales = createPresaleDraft($context, [[
        'product_id' => $context['product']->id,
        'quantity' => 5,
        'unit_price' => 200,
    ]]);
    $supply = Invoice::query()->where('supply_for_invoice_id', $sales->id)->firstOrFail();

    app(InvoiceDeletionService::class)->deleteDraft(
        $sales,
        InvoiceType::Sales,
        $context['store']->id,
        $context['branch']->id,
    );

    expect(Invoice::query()->whereKey($supply->id)->exists())->toBeFalse()
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Active)->count())->toBe(0)
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Released)->count())->toBe(1);
});
