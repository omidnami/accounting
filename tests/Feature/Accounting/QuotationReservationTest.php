<?php

use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Inventory\InventoryService;
use App\Services\Invoices\InvoiceDeletionService;
use App\Services\Sales\SalesService;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, warehouse: Warehouse, fiscalYear: FiscalYear, customer: Customer, product: Product, manager: User}
 */
function quotationContext(): array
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
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'QUOTATION-CUSTOMER',
        'name' => 'مشتری پیش‌فاکتور',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'credit_limit' => 10_000_000,
    ]);
    $product = Product::query()->create([
        'code' => 'QUOTATION-P-001',
        'name' => 'کالای پیش‌فاکتور',
        'purchase_price' => 100,
        'sale_price' => 200,
        'tax_rate' => 10,
    ]);
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();
    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-05-01',
        idempotencyKey: 'quotation-opening-stock',
        movementType: InventoryMovementType::Opening,
    );

    return compact('store', 'branch', 'warehouse', 'fiscalYear', 'customer', 'product', 'manager');
}

/**
 * @param  array<string, mixed>  $context
 */
function createQuotation(array $context, int|float $quantity = 5, string $date = '2026-05-02'): Invoice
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
        [[
            'product_id' => $context['product']->id,
            'quantity' => $quantity,
            'unit_price' => 200,
            'tax_rate' => 10,
        ]],
        null,
        false,
        InvoiceType::Quotation,
    );
}

it('creates a quotation that reserves stock without movement or journal', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 5);
    $reservation = InventoryReservation::query()->firstOrFail();
    $balance = InventoryBalance::query()->where('product_id', $context['product']->id)->firstOrFail();

    expect($quotation->type)->toBe(InvoiceType::Quotation)
        ->and($quotation->status)->toBe(InvoiceStatus::Draft)
        ->and($quotation->warehouse_id)->toBe($context['warehouse']->id)
        ->and($quotation->invoice_number)->toStartWith('QT-')
        ->and($reservation->quantity)->toBe('5.000')
        ->and($reservation->status)->toBe(InventoryReservationStatus::Active)
        ->and($reservation->source_id)->toBe($quotation->id)
        ->and($balance->quantity)->toBe('10.000')
        ->and(InventoryMovement::query()->where('source_type', Invoice::class)->where('source_id', $quotation->id)->exists())->toBeFalse()
        ->and(JournalEntry::query()->where('source_type', Invoice::class)->where('source_id', $quotation->id)->exists())->toBeFalse();
});

it('prevents a quotation from reserving more than available stock', function () {
    $context = quotationContext();
    createQuotation($context, 8);

    expect(fn () => createQuotation($context, 3))
        ->toThrow(DomainException::class);

    expect((float) InventoryReservation::query()->where('status', InventoryReservationStatus::Active)->sum('quantity'))
        ->toBe(8.0);
});

it('updates the reservation when the quotation is edited', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 6);

    app(SalesService::class)->updateDraft(
        $quotation,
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
            'quantity' => 2,
            'unit_price' => 200,
            'tax_rate' => 10,
        ]],
    );

    expect((float) InventoryReservation::query()->where('status', InventoryReservationStatus::Active)->sum('quantity'))
        ->toBe(2.0)
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Released)->count())
        ->toBe(1);
});

it('cancels a quotation and releases its reservation without deleting the document', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 3);
    $sales = app(SalesService::class);
    $cancelled = $sales->cancelQuotation($quotation, $context['manager']);

    expect($cancelled->status)->toBe(InvoiceStatus::Cancelled)
        ->and(Invoice::query()->whereKey($quotation->id)->exists())->toBeTrue()
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Active)->count())->toBe(0)
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Released)->count())->toBe(1)
        ->and(fn () => $sales->convertQuotation($cancelled, $context['manager']))
        ->toThrow(DomainException::class);
});

it('releases the reservation when a quotation is deleted', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 4);

    app(InvoiceDeletionService::class)->deleteDraft(
        $quotation,
        InvoiceType::Quotation,
        $context['store']->id,
        $context['branch']->id,
    );

    expect(Invoice::query()->whereKey($quotation->id)->exists())->toBeFalse()
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Active)->count())->toBe(0)
        ->and(InventoryReservation::query()->where('status', InventoryReservationStatus::Released)->count())->toBe(1);
});

it('converts a quotation to a sales draft idempotently and moves its reservation', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 5);
    $sales = app(SalesService::class);

    $invoice = $sales->convertQuotation($quotation, $context['manager']);
    $again = $sales->convertQuotation($quotation, $context['manager']);
    $reservation = InventoryReservation::query()->firstOrFail();

    expect($invoice->id)->toBe($again->id)
        ->and($invoice->type)->toBe(InvoiceType::Sales)
        ->and($invoice->source_quotation_id)->toBe($quotation->id)
        ->and($invoice->warehouse_id)->toBe($context['warehouse']->id)
        ->and($invoice->invoice_number)->toStartWith('SI-')
        ->and($reservation->source_id)->toBe($invoice->id)
        ->and($reservation->status)->toBe(InventoryReservationStatus::Active)
        ->and(InventoryReservation::query()->count())->toBe(1);
});

it('consumes the reservation and deducts inventory only when the converted invoice is confirmed', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 5);
    $sales = app(SalesService::class);
    $invoice = $sales->convertQuotation($quotation, $context['manager']);
    $confirmed = $sales->confirm($invoice, $context['warehouse']->id, $context['manager']);
    $balance = InventoryBalance::query()->where('product_id', $context['product']->id)->firstOrFail();
    $reservation = InventoryReservation::query()->firstOrFail();

    expect($confirmed->status)->toBe(InvoiceStatus::Confirmed)
        ->and($balance->quantity)->toBe('5.000')
        ->and($reservation->status)->toBe(InventoryReservationStatus::Consumed)
        ->and(InventoryMovement::query()->where('source_type', Invoice::class)->where('source_id', $invoice->id)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', Invoice::class)->where('source_id', $invoice->id)->exists())->toBeTrue();
});

it('confirms a direct sale from physical stock even when another quotation has a reservation', function () {
    $context = quotationContext();
    $quotation = createQuotation($context, 8);
    $sales = app(SalesService::class);
    $invoice = $sales->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => '2026-05-03',
        ],
        [[
            'product_id' => $context['product']->id,
            'quantity' => 3,
            'unit_price' => 200,
        ]],
    );

    $confirmed = $sales->confirm($invoice, $context['warehouse']->id, $context['manager']);

    expect($confirmed->status)->toBe(InvoiceStatus::Confirmed)
        ->and(InventoryBalance::query()->where('product_id', $context['product']->id)->value('quantity'))->toBe('7.000')
        ->and(InventoryReservation::query()
            ->where('source_id', $quotation->id)
            ->where('status', InventoryReservationStatus::Active)
            ->exists())->toBeTrue();
});

it('renders quotation pages and supports create, convert and delete over HTTP', function () {
    $context = quotationContext();
    $this->actingAs($context['manager'])
        ->get(route('quotations.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('quotations/Index'));

    $this->actingAs($context['manager'])
        ->get(route('quotations.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('sales/Create')
            ->where('document_type', 'quotation'));

    $this->actingAs($context['manager'])
        ->post(route('quotations.store'), [
            'submission_token' => (string) Str::uuid(),
            'customer_id' => $context['customer']->id,
            'invoice_date' => '2026-05-02',
            'warehouse_id' => $context['warehouse']->id,
            'items' => [[
                'product_id' => $context['product']->id,
                'quantity' => '4',
                'unit_price' => '200',
                'discount_amount' => '0',
                'tax_rate' => '10',
            ]],
        ])
        ->assertRedirect();

    $quotation = Invoice::query()->where('type', InvoiceType::Quotation)->firstOrFail();

    $this->actingAs($context['manager'])
        ->get(route('quotations.show', $quotation))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('quotations/Show')
            ->where('can_convert', true)
            ->where('reservations.0.quantity', '4.000'));

    $this->actingAs($context['manager'])
        ->post(route('quotations.convert', $quotation))
        ->assertRedirect();

    $invoice = Invoice::query()->where('source_quotation_id', $quotation->id)->firstOrFail();
    expect($invoice->type)->toBe(InvoiceType::Sales);

    $second = createQuotation($context, 1, '2026-05-04');
    $this->actingAs($context['manager'])
        ->delete(route('quotations.destroy', $second))
        ->assertRedirect(route('quotations.index'));

    expect(Invoice::query()->whereKey($second->id)->exists())->toBeFalse()
        ->and(InventoryReservation::query()->where('source_id', $second->id)->where('status', InventoryReservationStatus::Active)->exists())->toBeFalse();

    $third = createQuotation($context, 1, '2026-05-05');
    $this->actingAs($context['manager'])
        ->post(route('quotations.cancel', $third))
        ->assertRedirect(route('quotations.show', $third));

    expect($third->refresh()->status)->toBe(InvoiceStatus::Cancelled)
        ->and(InventoryReservation::query()->where('source_id', $third->id)->where('status', InventoryReservationStatus::Active)->exists())->toBeFalse();
});

it('protects quotations from roles without sales access', function () {
    $context = quotationContext();
    $warehouseUser = User::factory()->create();
    $warehouseUser->forceFill(['role' => UserRole::Warehouse])->save();

    $this->actingAs($warehouseUser)
        ->get(route('quotations.index'))
        ->assertForbidden();

    $this->actingAs($warehouseUser)
        ->post(route('quotations.store'), [])
        ->assertForbidden();
});
