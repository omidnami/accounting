<?php

use App\Enums\AccountingPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Enums\ValuationMethod;
use App\Models\AccountingPeriod;
use App\Models\Customer;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Accounting\JalaliDateService;
use App\Services\Accounting\PeriodClosingService;
use App\Services\Accounting\SettingService;
use App\Services\Inventory\InventoryService;
use App\Services\Purchasing\PurchaseReturnService;
use App\Services\Purchasing\PurchaseService;
use App\Services\Sales\SalesReturnService;
use App\Services\Sales\SalesService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function invoiceReturnUiContext(UserRole $role = UserRole::Manager, bool $fifo = false): array
{
    app(AccountSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;

    if ($fifo) {
        $branch->update(['valuation_method' => ValuationMethod::Fifo]);
    }

    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->first()
        ?? app(FiscalYearSetupService::class)->setupJalaliYear(
            $store,
            app(JalaliDateService::class)->currentYear(),
        );
    $user = User::factory()->create();
    $user->forceFill(['role' => $role])->save();
    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'RETURN-UI-CUSTOMER',
        'name' => 'مشتری مرجوعی',
        'is_active' => true,
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 100_000_000,
        'is_active' => true,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'RETURN-UI-SUPPLIER',
        'name' => 'تأمین‌کننده مرجوعی',
        'is_active' => true,
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
        'is_active' => true,
    ]);
    $product = Product::query()->create([
        'code' => 'RETURN-UI-PRODUCT',
        'name' => 'کالای مرجوعی',
        'purchase_price' => 200,
        'sale_price' => 300,
        'tax_rate' => 10,
        'is_active' => true,
    ]);
    $date = $fiscalYear->starts_on->toDateString();
    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 20,
        unitCost: 200,
        movementDate: $date,
        idempotencyKey: 'return-ui-opening-'.$user->id,
        movementType: InventoryMovementType::Opening,
    );
    $sales = app(SalesService::class);
    $salesInvoice = $sales->createDraft(
        [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'customer_id' => $customer->id,
            'invoice_date' => $date,
            'created_by' => $user->id,
        ],
        [[
            'product_id' => $product->id,
            'quantity' => 4,
            'unit_price' => 300,
            'discount_amount' => 40,
            'tax_rate' => 10,
        ]],
        'return-ui-sale-'.$user->id,
    );
    $salesInvoice = $sales->confirm($salesInvoice, $warehouse->id, $user);
    $purchases = app(PurchaseService::class);
    $purchaseInvoice = $purchases->createDraft(
        [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => $date,
            'created_by' => $user->id,
        ],
        [[
            'product_id' => $product->id,
            'quantity' => 6,
            'unit_price' => 200,
            'discount_amount' => 0,
            'tax_rate' => 10,
        ]],
        'return-ui-purchase-'.$user->id,
    );
    $purchaseInvoice = $purchases->confirm(
        $purchaseInvoice,
        $warehouse->id,
        $user,
    );

    return compact(
        'store',
        'branch',
        'warehouse',
        'fiscalYear',
        'user',
        'customer',
        'supplier',
        'product',
        'salesInvoice',
        'purchaseInvoice',
        'date',
    );
}

/**
 * @return array<string, mixed>
 */
function salesReturnUiPayload(array $context, array $overrides = []): array
{
    return array_replace([
        'submission_token' => fake()->uuid(),
        'return_date' => $context['date'],
        'items' => [[
            'invoice_item_id' => $context['salesInvoice']->items()->firstOrFail()->id,
            'quantity' => '2',
        ]],
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function purchaseReturnUiPayload(array $context, array $overrides = []): array
{
    return array_replace([
        'submission_token' => fake()->uuid(),
        'return_date' => $context['date'],
        'notes' => 'مرجوعی آزمایشی خرید',
        'items' => [[
            'invoice_item_id' => $context['purchaseInvoice']->items()->firstOrFail()->id,
            'quantity' => '2',
        ]],
    ], $overrides);
}

it('protects sales and purchase return interfaces by role', function () {
    $this->get(route('sales.returns.create', 1))
        ->assertRedirect(route('login'));

    $context = invoiceReturnUiContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('sales.returns.create', $context['salesInvoice']))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get(route('purchases.returns.create', $context['purchaseInvoice']))
        ->assertForbidden();
});

it('allows managers and accountants to open return forms', function (UserRole $role) {
    $context = invoiceReturnUiContext($role);

    $this->actingAs($context['user'])
        ->get(route('sales.returns.create', $context['salesInvoice']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('returns/Create')
            ->where('kind', 'sales')
            ->has('items', 1)
            ->where('items.0.returnable_quantity', '4.000'));

    $this->actingAs($context['user'])
        ->get(route('purchases.returns.create', $context['purchaseInvoice']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('returns/Create')
            ->where('kind', 'purchase')
            ->has('items', 1));
})->with([
    'manager' => [UserRole::Manager],
    'accountant' => [UserRole::Accountant],
]);

it('rejects a sales return draft dated inside a closed period', function () {
    $context = invoiceReturnUiContext();
    $period = AccountingPeriod::query()
        ->where('fiscal_year_id', $context['fiscalYear']->id)
        ->whereDate('starts_on', '<=', $context['date'])
        ->whereDate('ends_on', '>=', $context['date'])
        ->firstOrFail();
    app(PeriodClosingService::class)->closePeriod(
        $context['store'],
        $period,
        AccountingPeriodStatus::Closed,
        $context['user'],
        'بستن دوره برای آزمون مرجوعی',
    );

    $this->actingAs($context['user'])
        ->post(
            route('sales.returns.store', $context['salesInvoice']),
            salesReturnUiPayload($context),
        )
        ->assertSessionHasErrors('return');

    expect(Invoice::query()->where('type', InvoiceType::SalesReturn)->count())->toBe(0);
});

it('creates an idempotent sales return draft and confirms it', function () {
    $context = invoiceReturnUiContext();
    $payload = salesReturnUiPayload($context);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), $payload)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $return = Invoice::query()
        ->where('type', InvoiceType::SalesReturn)
        ->firstOrFail();
    $showUrl = route('sales.returns.show', $return);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), $payload)
        ->assertRedirect($showUrl);

    expect(Invoice::query()->where('type', InvoiceType::SalesReturn)->count())
        ->toBe(1);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), array_replace(
            $payload,
            ['items' => [[
                'invoice_item_id' => $context['salesInvoice']->items()->firstOrFail()->id,
                'quantity' => '3',
            ]]],
        ))
        ->assertSessionHasErrors('return');

    $this->actingAs($context['user'])
        ->get($showUrl)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('returns/Show')
            ->where('return_invoice.status', 'draft')
            ->where('parent.id', $context['salesInvoice']->id));

    $this->actingAs($context['user'])
        ->post(route('sales.returns.confirm', $return), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertRedirect($showUrl)
        ->assertSessionHasNoErrors();

    $this->actingAs($context['user'])
        ->post(route('sales.returns.confirm', $return), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertRedirect($showUrl)
        ->assertSessionHasNoErrors();

    $otherWarehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'RETURN-UI-OTHER',
        'name' => 'انبار دیگر مرجوعی',
        'is_active' => true,
        'is_default' => false,
    ]);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.confirm', $return), [
            'warehouse_id' => $otherWarehouse->id,
        ])
        ->assertSessionHasErrors('return');

    $this->actingAs($context['user'])
        ->delete(route('sales.returns.destroy', $return))
        ->assertSessionHasErrors('return');

    $entry = JournalEntry::query()
        ->where('source_type', Invoice::class)
        ->where('source_id', $return->id)
        ->firstOrFail();

    expect($return->refresh()->status)->toBe(InvoiceStatus::Confirmed)
        ->and($return->items)->toHaveCount(1)
        ->and(JournalEntry::query()
            ->where('source_type', Invoice::class)
            ->where('source_id', $return->id)
            ->count())->toBe(1)
        ->and($entry->totalDebit())->toBe($entry->totalCredit())
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['warehouse']->id)
            ->where('product_id', $context['product']->id)
            ->value('quantity'))->toBe('24.000');
});

it('edits a sales return draft without changing confirmed returns', function () {
    $context = invoiceReturnUiContext();
    $item = $context['salesInvoice']->items()->firstOrFail();

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), [
            'submission_token' => fake()->uuid(),
            'return_date' => $context['date'],
            'items' => [[
                'invoice_item_id' => $item->id,
                'quantity' => '1',
            ]],
        ])
        ->assertRedirect();

    $return = Invoice::query()
        ->where('type', InvoiceType::SalesReturn)
        ->firstOrFail();

    $this->actingAs($context['user'])
        ->get(route('sales.returns.edit', $return))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('returns/Create')
            ->where('return_invoice.id', $return->id)
            ->where('current_items.0.invoice_item_id', $item->id)
            ->where('current_items.0.quantity', '1.000'));

    $this->actingAs($context['user'])
        ->put(route('sales.returns.update', $return), [
            'submission_token' => fake()->uuid(),
            'return_date' => $context['date'],
            'items' => [[
                'invoice_item_id' => $item->id,
                'quantity' => '3',
            ]],
        ])
        ->assertRedirect(route('sales.returns.show', $return))
        ->assertSessionHasNoErrors();

    expect($return->refresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($return->items)->toHaveCount(1)
        ->and($return->items->first()->quantity)->toBe('3.000')
        ->and($return->subtotal)->toBe('900.00')
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['warehouse']->id)
            ->where('product_id', $context['product']->id)
            ->value('quantity'))->toBe('22.000');
});

it('edits purchase return notes and rejects editing a confirmed return', function () {
    $context = invoiceReturnUiContext();
    $item = $context['purchaseInvoice']->items()->firstOrFail();

    $this->actingAs($context['user'])
        ->post(route('purchases.returns.store', $context['purchaseInvoice']), [
            'submission_token' => fake()->uuid(),
            'return_date' => $context['date'],
            'notes' => 'یادداشت اولیه',
            'items' => [[
                'invoice_item_id' => $item->id,
                'quantity' => '1',
            ]],
        ])
        ->assertRedirect();
    $return = Invoice::query()
        ->where('type', InvoiceType::PurchaseReturn)
        ->firstOrFail();

    $this->actingAs($context['user'])
        ->put(route('purchases.returns.update', $return), [
            'submission_token' => fake()->uuid(),
            'return_date' => $context['date'],
            'notes' => 'یادداشت ویرایش‌شده',
            'items' => [[
                'invoice_item_id' => $item->id,
                'quantity' => '2',
            ]],
        ])
        ->assertRedirect(route('purchases.returns.show', $return))
        ->assertSessionHasNoErrors();

    expect($return->refresh()->notes)->toBe('یادداشت ویرایش‌شده')
        ->and($return->items->first()->quantity)->toBe('2.000');

    $this->actingAs($context['user'])
        ->post(route('purchases.returns.confirm', $return), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertRedirect(route('purchases.returns.show', $return));

    $this->actingAs($context['user'])
        ->put(route('purchases.returns.update', $return), [
            'submission_token' => fake()->uuid(),
            'return_date' => $context['date'],
            'items' => [[
                'invoice_item_id' => $item->id,
                'quantity' => '1',
            ]],
        ])
        ->assertSessionHasErrors('return');
});

it('confirms a purchase return and deletes a draft safely', function () {
    $context = invoiceReturnUiContext();
    $payload = purchaseReturnUiPayload($context);

    $this->actingAs($context['user'])
        ->post(route('purchases.returns.store', $context['purchaseInvoice']), $payload)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $return = Invoice::query()
        ->where('type', InvoiceType::PurchaseReturn)
        ->firstOrFail();

    $this->actingAs($context['user'])
        ->post(route('purchases.returns.confirm', $return), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertRedirect(route('purchases.returns.show', $return))
        ->assertSessionHasNoErrors();

    expect($return->refresh()->status)->toBe(InvoiceStatus::Confirmed)
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['warehouse']->id)
            ->where('product_id', $context['product']->id)
            ->value('quantity'))->toBe('20.000');

    $draft = app(PurchaseReturnService::class)->createDraft(
        $context['purchaseInvoice'],
        [[
            'invoice_item_id' => $context['purchaseInvoice']->items()->firstOrFail()->id,
            'quantity' => '1',
        ]],
        $context['date'],
        $context['user']->id,
    );

    $this->actingAs($context['user'])
        ->delete(route('purchases.returns.destroy', $draft))
        ->assertRedirect(route('purchases.show', $context['purchaseInvoice']));

    expect(Invoice::query()->whereKey($draft->id)->exists())->toBeFalse();
});

it('rejects a return dated before its original invoice', function () {
    $context = invoiceReturnUiContext();
    $before = CarbonImmutable::parse($context['date'])->subDay()->toDateString();

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), salesReturnUiPayload(
            $context,
            ['return_date' => $before],
        ))
        ->assertSessionHasErrors('return');

    expect(Invoice::query()->where('type', InvoiceType::SalesReturn)->exists())
        ->toBeFalse();
});

it('rechecks returnable quantities when confirming competing drafts', function () {
    $context = invoiceReturnUiContext();
    $service = app(SalesReturnService::class);
    $itemId = $context['salesInvoice']->items()->firstOrFail()->id;
    $first = $service->createDraft(
        $context['salesInvoice'],
        [['invoice_item_id' => $itemId, 'quantity' => '3']],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );
    $second = $service->createDraft(
        $context['salesInvoice'],
        [['invoice_item_id' => $itemId, 'quantity' => '3']],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );

    $service->confirm($first, $context['warehouse']->id, $context['user']);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.confirm', $second), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertSessionHasErrors('return');

    expect($second->refresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($first->refresh()->status)->toBe(InvoiceStatus::Confirmed);
});

it('allocates the residual discount and tax to the final partial return', function () {
    $context = invoiceReturnUiContext();
    $service = app(SalesReturnService::class);
    $sales = app(SalesService::class);
    $invoice = $sales->createDraft(
        [
            'store_id' => $context['store']->id,
            'branch_id' => $context['branch']->id,
            'fiscal_year_id' => $context['fiscalYear']->id,
            'customer_id' => $context['customer']->id,
            'invoice_date' => $context['date'],
            'created_by' => $context['user']->id,
        ],
        [[
            'product_id' => $context['product']->id,
            'quantity' => 3,
            'unit_price' => 300,
            'discount_amount' => 40,
            'tax_rate' => 10,
        ]],
        'return-ui-rounding-sale-'.$context['user']->id,
    );
    $invoice = $sales->confirm($invoice, $context['warehouse']->id, $context['user']);
    $item = $invoice->items()->firstOrFail();

    $first = $service->createDraft(
        $invoice,
        [['invoice_item_id' => $item->id, 'quantity' => '2']],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );
    $service->confirm($first, $context['warehouse']->id, $context['user']);
    $final = $service->createDraft(
        $invoice,
        [['invoice_item_id' => $item->id, 'quantity' => '1']],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );
    $service->confirm($final, $context['warehouse']->id, $context['user']);

    $confirmedReturns = Invoice::query()
        ->where('parent_invoice_id', $invoice->id)
        ->where('type', InvoiceType::SalesReturn)
        ->where('status', InvoiceStatus::Confirmed);
    $returnedSubtotal = Decimal::normalize(
        (string) (clone $confirmedReturns)->sum('subtotal'),
        2,
    );
    $returnedDiscount = Decimal::normalize(
        (string) (clone $confirmedReturns)->sum('discount_total'),
        2,
    );
    $returnedTax = Decimal::normalize(
        (string) (clone $confirmedReturns)->sum('tax_total'),
        2,
    );
    $returnedTotal = Decimal::normalize(
        (string) (clone $confirmedReturns)->sum('total'),
        2,
    );
    $returnedCost = Decimal::normalize(
        (string) InvoiceItem::query()
            ->where('parent_invoice_item_id', $item->id)
            ->whereHas('invoice', fn ($query) => $query
                ->where('type', InvoiceType::SalesReturn)
                ->where('status', InvoiceStatus::Confirmed))
            ->sum('total_cost_snapshot'),
        2,
    );

    expect($returnedSubtotal)->toBe($invoice->subtotal)
        ->and($returnedDiscount)->toBe($invoice->discount_total)
        ->and($returnedTax)->toBe($invoice->tax_total)
        ->and($returnedTotal)->toBe($invoice->total)
        ->and($returnedCost)->toBe($item->total_cost_snapshot)
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Reversed);
});

it('carries the cost center from a sales invoice into its return', function () {
    $context = invoiceReturnUiContext();
    $costType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $costCenter = DimensionValue::query()->create([
        'dimension_type_id' => $costType->id,
        'store_id' => $context['store']->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'RETURN-CC',
        'name' => 'مرکز هزینه مرجوعی',
        'is_active' => true,
        'version' => 1,
    ]);
    $sales = app(SalesService::class);
    $invoice = $sales->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscalYear']->id,
        'customer_id' => $context['customer']->id,
        'invoice_date' => $context['date'],
        'cost_center_dimension_value_id' => $costCenter->id,
        'created_by' => $context['user']->id,
    ], [[
        'product_id' => $context['product']->id,
        'quantity' => 2,
        'unit_price' => 300,
        'discount_amount' => 0,
        'tax_rate' => 10,
    ]], 'return-center-'.$context['user']->id);
    $context['salesInvoice'] = $sales->confirm($invoice, $context['warehouse']->id, $context['user']);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.store', $context['salesInvoice']), salesReturnUiPayload($context))
        ->assertRedirect();

    $return = Invoice::query()->where('type', InvoiceType::SalesReturn)->latest('id')->firstOrFail();

    expect($return->cost_center_dimension_value_id)->toBe($costCenter->id);

    $this->actingAs($context['user'])
        ->post(route('sales.returns.confirm', $return), [
            'warehouse_id' => $context['warehouse']->id,
        ])
        ->assertRedirect();

    $entry = JournalEntry::query()
        ->where('source_type', $return->getMorphClass())
        ->where('source_id', $return->id)
        ->where('status', 'posted')
        ->firstOrFail();
    $cogsAccountId = app(SettingService::class)
        ->defaultAccountId('cogs', $context['store']->id);
    $cogsLine = $entry->lines()->where('account_id', $cogsAccountId)->firstOrFail();

    expect($cogsLine->dimensions()->where('dimension_type_id', $costType->id)->exists())->toBeTrue();
});

it('restores the original fifo layer when confirming a sales return', function () {
    $context = invoiceReturnUiContext(UserRole::Manager, true);
    $service = app(SalesReturnService::class);
    $saleMovement = InventoryMovement::query()
        ->where('source_type', $context['salesInvoice']->getMorphClass())
        ->where('source_id', $context['salesInvoice']->id)
        ->where('movement_type', InventoryMovementType::Sale)
        ->firstOrFail();
    $layerBefore = InventoryCostLayer::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['product']->id)
        ->orderBy('id')
        ->firstOrFail();
    $layerQuantityBeforeReturn = $layerBefore->quantity_remaining;

    $return = $service->createDraft(
        $context['salesInvoice'],
        [[
            'invoice_item_id' => $context['salesInvoice']->items()->firstOrFail()->id,
            'quantity' => '2',
        ]],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );
    $confirmed = $service->confirm($return, $context['warehouse']->id, $context['user']);

    $returnMovement = InventoryMovement::query()
        ->where('source_type', $confirmed->getMorphClass())
        ->where('source_id', $confirmed->id)
        ->where('movement_type', InventoryMovementType::SalesReturn)
        ->firstOrFail();
    $layerAfter = $layerBefore->refresh();
    $balance = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['product']->id)
        ->firstOrFail();

    expect($saleMovement->total_cost)->toBe('800.00')
        ->and($layerQuantityBeforeReturn)->toBe('16.000')
        ->and($returnMovement->cost_source_movement_id)->toBe($saleMovement->id)
        ->and($returnMovement->total_cost)->toBe('400.00')
        ->and($layerAfter->quantity_remaining)->toBe('18.000')
        ->and($layerAfter->value_remaining)->toBe('3600.00')
        ->and($balance->quantity)->toBe('24.000')
        ->and($balance->inventory_value)->toBe('4800.00');
});

it('returns the correct fifo movement when an invoice has duplicate product lines', function () {
    $context = invoiceReturnUiContext(UserRole::Manager, true);
    $sales = app(SalesService::class);
    $invoice = $sales->createDraft([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscalYear']->id,
        'customer_id' => $context['customer']->id,
        'invoice_date' => $context['date'],
        'created_by' => $context['user']->id,
    ], [
        [
            'product_id' => $context['product']->id,
            'quantity' => 2,
            'unit_price' => 300,
            'tax_rate' => 10,
        ],
        [
            'product_id' => $context['product']->id,
            'quantity' => 5,
            'unit_price' => 300,
            'tax_rate' => 10,
        ],
    ], 'return-ui-duplicate-lines-sale');
    $invoice = $sales->confirm($invoice, $context['warehouse']->id, $context['user']);
    $secondItem = $invoice->items->last();
    $return = app(SalesReturnService::class)->createDraft(
        $invoice,
        [['invoice_item_id' => $secondItem->id, 'quantity' => '5']],
        $context['date'],
        $context['user']->id,
        (string) Str::uuid(),
    );
    $confirmed = app(SalesReturnService::class)->confirm(
        $return,
        $context['warehouse']->id,
        $context['user'],
    );

    expect($confirmed->status)->toBe(InvoiceStatus::Confirmed)
        ->and($confirmed->items()->firstOrFail()->base_quantity)->toBe('5.000');
});
