<?php

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\JournalEntryKind;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Accounting\PostingService;
use App\Services\Branches\BranchContextService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function branchScopeContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $year = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'BRANCH-SCOPE-CUSTOMER',
        'name' => 'Customer',
    ]);
    $customer = Customer::query()->create([
        'party_id' => $party->id,
        'credit_limit' => 100_000_000,
        'is_active' => true,
    ]);
    $second = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'SECOND',
        'name' => 'Second branch',
        'is_active' => true,
    ]);
    app(FiscalYearSetupService::class)->ensureSequences($year);

    return compact('store', 'year', 'manager', 'customer', 'second');
}

it('creates document sequences for every active branch', function () {
    $context = branchScopeContext();

    expect(DocumentSequence::query()->where('fiscal_year_id', $context['year']->id)->count())
        ->toBe(count(DocumentType::cases()) * 2);
});

it('allows the same document number in different branches but not within one branch', function () {
    $context = branchScopeContext();
    $number = app(DocumentNumberService::class)->next(
        $context['store']->id,
        $context['second']->id,
        $context['year']->id,
        DocumentType::SalesInvoice,
    );
    $default = $context['store']->defaultBranch;
    $attributes = [
        'store_id' => $context['store']->id,
        'fiscal_year_id' => $context['year']->id,
        'invoice_number' => $number,
        'customer_id' => $context['customer']->id,
        'invoice_date' => $context['year']->starts_on->toDateString(),
        'type' => InvoiceType::Sales,
        'status' => InvoiceStatus::Draft,
        'created_by' => $context['manager']->id,
    ];
    Invoice::query()->create([...$attributes, 'branch_id' => $default->id]);
    Invoice::query()->create([...$attributes, 'branch_id' => $context['second']->id]);

    expect(Invoice::query()->where('invoice_number', $number)->count())->toBe(2);

    Invoice::query()->create([...$attributes, 'branch_id' => $context['second']->id]);
})->throws(UniqueConstraintViolationException::class);

it('falls back to the default branch when the assigned branch is inactive', function () {
    $context = branchScopeContext();
    $user = User::factory()->create([
        'role' => UserRole::Warehouse,
        'branch_id' => $context['second']->id,
    ]);

    expect(app(BranchContextService::class)->active($user, $context['store'])->id)
        ->toBe($context['second']->id);

    $context['second']->update(['is_active' => false]);

    expect(app(BranchContextService::class)->active($user, $context['store'])->id)
        ->toBe($context['store']->defaultBranch()->firstOrFail()->id);
});

it('switches the active branch in session and falls back to the default when stale', function () {
    $context = branchScopeContext();
    $service = app(BranchContextService::class);

    $service->switch($context['manager'], $context['second']);

    expect(session('active_branch_id'))->toBe($context['second']->id)
        ->and($service->active($context['manager'], $context['store'])->id)
        ->toBe($context['second']->id);

    $context['second']->update([
        'is_active' => false,
        'lifecycle_status' => 'inactive',
    ]);

    expect($service->active($context['manager'], $context['store'])->id)
        ->toBe($context['store']->defaultBranch()->firstOrFail()->id);
});

it('prevents regular users from switching branches', function () {
    $context = branchScopeContext();
    $cashier = User::factory()->create([
        'role' => UserRole::Cashier,
        'branch_id' => $context['second']->id,
    ]);

    expect(fn () => app(BranchContextService::class)->switch(
        $cashier,
        $context['second'],
    ))->toThrow(DomainException::class, 'مجاز نیست');

    $this->actingAs($cashier)
        ->patch(route('branches.switch'), ['branch_id' => $context['second']->id])
        ->assertForbidden();
});

it('shares the active branch and the switchable branch list with the frontend', function () {
    $context = branchScopeContext();

    $this->actingAs($context['manager'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('branch_context.current.id', $context['store']->defaultBranch->id)
            ->where('branch_context.can_switch', true)
            ->has('branch_context.branches', 2));

    $cashier = User::factory()->create([
        'role' => UserRole::Cashier,
        'branch_id' => $context['second']->id,
    ]);

    $this->actingAs($cashier)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('branch_context.current.id', $context['second']->id)
            ->where('branch_context.can_switch', false)
            ->has('branch_context.branches', 0));
});

it('scopes stock count and check document numbers to branch', function () {
    $context = branchScopeContext();
    $defaultWarehouse = $context['store']->defaultBranch
        ->warehouses()
        ->where('is_default', true)
        ->firstOrFail();
    $secondWarehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['second']->id,
        'code' => 'SECOND-MAIN',
        'name' => 'انبار شعبه دوم',
        'is_default' => true,
        'is_active' => true,
    ]);
    $period = $context['year']->periods()->orderBy('starts_on')->firstOrFail();
    $numbers = app(DocumentNumberService::class);
    $stockNumber = $numbers->next(
        $context['store']->id,
        $context['store']->defaultBranch->id,
        $context['year']->id,
        DocumentType::StockCount,
    );
    $secondStockNumber = $numbers->next(
        $context['store']->id,
        $context['second']->id,
        $context['year']->id,
        DocumentType::StockCount,
    );

    expect($secondStockNumber)->toBe($stockNumber);

    $stockRow = fn (int $branchId, int $warehouseId): array => [
        'store_id' => $context['store']->id,
        'branch_id' => $branchId,
        'warehouse_id' => $warehouseId,
        'fiscal_year_id' => $context['year']->id,
        'accounting_period_id' => $period->id,
        'count_number' => $stockNumber,
        'count_date' => $context['year']->starts_on->toDateString(),
        'status' => 'draft',
        'idempotency_key' => 'branch-stock-'.$branchId,
        'created_at' => now(),
        'updated_at' => now(),
    ];
    DB::table('stock_counts')->insert($stockRow($context['store']->defaultBranch->id, $defaultWarehouse->id));
    DB::table('stock_counts')->insert($stockRow($context['second']->id, $secondWarehouse->id));

    expect(DB::table('stock_counts')->where('count_number', $stockNumber)->count())->toBe(2);

    expect(fn () => DB::table('stock_counts')->insert(
        $stockRow($context['second']->id, $secondWarehouse->id) + ['idempotency_key' => 'branch-stock-duplicate'],
    ))->toThrow(UniqueConstraintViolationException::class);

    $checkNumber = $numbers->next(
        $context['store']->id,
        $context['store']->defaultBranch->id,
        $context['year']->id,
        DocumentType::Check,
    );
    $secondCheckNumber = $numbers->next(
        $context['store']->id,
        $context['second']->id,
        $context['year']->id,
        DocumentType::Check,
    );

    expect($secondCheckNumber)->toBe($checkNumber);

    $checkRow = fn (int $branchId): array => [
        'store_id' => $context['store']->id,
        'branch_id' => $branchId,
        'fiscal_year_id' => $context['year']->id,
        'check_number' => 'CHK-'.$branchId,
        'document_number' => $checkNumber,
        'bank_name' => 'Bank',
        'amount' => '100.00',
        'due_date' => $context['year']->starts_on->toDateString(),
        'type' => 'receivable',
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
    ];
    DB::table('checks')->insert($checkRow($context['store']->defaultBranch->id));
    DB::table('checks')->insert($checkRow($context['second']->id));

    expect(DB::table('checks')->where('document_number', $checkNumber)->count())->toBe(2);

    expect(fn () => DB::table('checks')->insert($checkRow($context['second']->id)))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('rejects an inventory transfer source outside the active branch but allows a cross-branch destination', function () {
    $context = branchScopeContext();
    $first = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['second']->id,
        'code' => 'SECOND-A',
        'name' => 'انبار دوم الف',
        'is_default' => true,
        'is_active' => true,
    ]);
    $second = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['second']->id,
        'code' => 'SECOND-B',
        'name' => 'انبار دوم ب',
        'is_default' => false,
        'is_active' => true,
    ]);
    $product = Product::query()->create([
        'code' => 'BRANCH-SCOPE-PRODUCT',
        'name' => 'کالای انتقال بین شعبه',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.store'), [
            'submission_token' => (string) Str::uuid(),
            'source_warehouse_id' => $first->id,
            'destination_warehouse_id' => $second->id,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => '1',
            ]],
            'transfer_date' => $context['year']->starts_on->toDateString(),
        ])
        ->assertSessionHasErrors(['source_warehouse_id'])
        ->assertSessionDoesntHaveErrors(['destination_warehouse_id']);
});

it('shows opening inventory for the active branch only', function () {
    $context = branchScopeContext();
    $secondWarehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['second']->id,
        'code' => 'SECOND-OPENING',
        'name' => 'انبار افتتاحیه دوم',
        'is_default' => true,
        'is_active' => true,
    ]);
    app(BranchContextService::class)->switch($context['manager'], $context['second']);

    $this->actingAs($context['manager'])
        ->get(route('inventory-openings.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('warehouses.0.id', $secondWarehouse->id));
});

it('aggregates financial reports across branches for managers', function () {
    $context = branchScopeContext();
    $cash = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1101')
        ->firstOrFail();
    $sales = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '4101')
        ->firstOrFail();
    $period = $context['year']->periods()->orderBy('starts_on')->firstOrFail();
    $posting = app(PostingService::class);

    foreach ([
        $context['store']->defaultBranch->id => '100.00',
        $context['second']->id => '200.00',
    ] as $branchId => $amount) {
        $posting->post([
            'store_id' => $context['store']->id,
            'branch_id' => $branchId,
            'fiscal_year_id' => $context['year']->id,
            'accounting_period_id' => $period->id,
            'entry_kind' => JournalEntryKind::Manual,
            'entry_date' => $context['year']->starts_on->toDateString(),
            'description' => 'درآمد گزارش تجمیعی',
            'created_by' => $context['manager']->id,
        ], [
            ['account_id' => $cash->id, 'debit' => $amount, 'credit' => '0.00'],
            ['account_id' => $sales->id, 'debit' => '0.00', 'credit' => $amount],
        ], $context['manager']);
    }

    $this->actingAs($context['manager'])
        ->get(route('reports.index', [
            'from' => $context['year']->starts_on->toDateString(),
            'to' => $context['year']->ends_on->toDateString(),
            'branch_scope' => 'all',
        ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.branch_scope', 'all')
            ->has('branches', 2)
            ->where('trialBalance.total_debit', '300.00'));

    $this->actingAs($context['manager'])
        ->get(route('reports.index', [
            'from' => $context['year']->starts_on->toDateString(),
            'to' => $context['year']->ends_on->toDateString(),
        ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.branch_scope', 'active')
            ->where('trialBalance.total_debit', '100.00'));
});

it('denies aggregate reports to users without branch management permission', function () {
    $context = branchScopeContext();
    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->get(route('reports.index', ['branch_scope' => 'all']))
        ->assertForbidden();
});

it('aggregates tax reports across branches for managers and denies others', function () {
    $context = branchScopeContext();

    $this->actingAs($context['manager'])
        ->get(route('reports.tax', [
            'from' => $context['year']->starts_on->toDateString(),
            'to' => $context['year']->ends_on->toDateString(),
            'branch_scope' => 'all',
        ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.branch_scope', 'all')
            ->has('branches', 2)
            ->has('report.summary'));

    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->get(route('reports.tax', ['branch_scope' => 'all']))
        ->assertForbidden();
});
