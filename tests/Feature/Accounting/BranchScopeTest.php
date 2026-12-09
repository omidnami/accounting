<?php

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Store;
use App\Models\User;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Branches\BranchContextService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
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
