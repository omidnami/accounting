<?php

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CapitalTransaction;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\Reporting\CashFlowReportService;
use App\Services\Treasury\CapitalTransactionService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{
 *     store: Store, branch: Branch, fiscal_year: FiscalYear, manager: User,
 *     bank: TreasuryAccount, party: Party, capital: Account,
 *     drawings: Account, fixed_assets: Account, expense: Account
 * }
 */
function capitalContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $bank = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'bank')
        ->where('is_active', true)
        ->firstOrFail();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'CAPITAL-OWNER',
        'name' => 'مالک سرمایه',
        'is_active' => true,
    ]);
    $account = fn (string $code): Account => Account::query()
        ->where('store_id', $store->id)
        ->where('code', $code)
        ->firstOrFail();

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
        'bank' => $bank,
        'party' => $party,
        'capital' => $account('3101'),
        'drawings' => $account('3201'),
        'fixed_assets' => $account('1201'),
        'expense' => $account('5105'),
    ];
}

/**
 * @param  array<string, mixed>  $context
 * @param  array<string, mixed>  $overrides
 */
function postCapitalTransaction(
    array $context,
    array $overrides = [],
    ?string $token = null,
): CapitalTransaction {
    $data = array_replace([
        'kind' => 'contribution',
        'settlement_type' => 'cash',
        'treasury_account_id' => $context['bank']->id,
        'asset_account_id' => null,
        'party_id' => null,
        'amount' => '1000.00',
        'reference' => null,
        'description' => null,
    ], $overrides);

    return app(CapitalTransactionService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        (string) $data['kind'],
        (string) $data['settlement_type'],
        $data['treasury_account_id'] === null ? null : (int) $data['treasury_account_id'],
        $data['asset_account_id'] === null ? null : (int) $data['asset_account_id'],
        $data['party_id'] === null ? null : (int) $data['party_id'],
        $data['amount'],
        $data['reference'],
        $data['description'],
        $context['manager'],
        $token ?? (string) Str::uuid(),
    );
}

it('posts a cash capital contribution as financing inflow', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context);

    $entry = JournalEntry::query()
        ->where('source_type', $transaction->getMorphClass())
        ->where('source_id', $transaction->id)
        ->with('lines')
        ->firstOrFail();
    $bankLine = $entry->lines->firstWhere('account_id', $context['bank']->gl_account_id);
    $capitalLine = $entry->lines->firstWhere('account_id', $context['capital']->id);

    expect($transaction->document_number)->toStartWith('CAP-')
        ->and($transaction->amount)->toBe('1000.00')
        ->and($transaction->journal_entry_id)->toBe($entry->id)
        ->and($bankLine->debit)->toBe('1000.00')
        ->and($bankLine->cashflow_category)->toBe('financing')
        ->and($bankLine->dimensions()->count())->toBe(1)
        ->and($capitalLine->credit)->toBe('1000.00')
        ->and($capitalLine->cashflow_category)->toBe('non_cash');

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('1000.00')
        ->and($cashFlow['outflow_total'])->toBe('0.00');

    expect(AuditLog::query()
        ->where('auditable_type', $transaction->getMorphClass())
        ->where('auditable_id', $transaction->id)
        ->where('event', 'posted')
        ->exists())->toBeTrue();
});

it('posts a cash capital withdrawal as financing outflow', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context, [
        'kind' => 'withdrawal',
        'amount' => '400.00',
    ]);

    $entry = $transaction->journalEntry()->with('lines')->firstOrFail();

    expect($transaction->document_number)->toStartWith('WDR-')
        ->and($entry->lines->firstWhere('account_id', $context['drawings']->id)?->debit)
        ->toBe('400.00')
        ->and($entry->lines->firstWhere('account_id', $context['bank']->gl_account_id)?->credit)
        ->toBe('400.00');

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('0.00')
        ->and($cashFlow['outflow_total'])->toBe('400.00');
});

it('posts a non-cash capital contribution against a non-current asset', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context, [
        'settlement_type' => 'non_cash',
        'treasury_account_id' => null,
        'asset_account_id' => $context['fixed_assets']->id,
        'amount' => '2500.00',
    ]);

    $entry = $transaction->journalEntry()->with('lines')->firstOrFail();

    expect($entry->lines->firstWhere('account_id', $context['fixed_assets']->id)?->debit)
        ->toBe('2500.00')
        ->and($entry->lines->firstWhere('account_id', $context['capital']->id)?->credit)
        ->toBe('2500.00')
        ->and($transaction->treasury_account_id)->toBeNull();

    $cashFlow = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $context['fiscal_year']->starts_on->toDateString(),
        $context['fiscal_year']->starts_on->toDateString(),
        $context['branch']->id,
    );

    expect($cashFlow['inflow_total'])->toBe('0.00')
        ->and($cashFlow['outflow_total'])->toBe('0.00');
});

it('posts a non-cash capital withdrawal from a non-current asset', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context, [
        'kind' => 'withdrawal',
        'settlement_type' => 'non_cash',
        'treasury_account_id' => null,
        'asset_account_id' => $context['fixed_assets']->id,
        'amount' => '700.00',
    ]);

    $entry = $transaction->journalEntry()->with('lines')->firstOrFail();

    expect($entry->lines->firstWhere('account_id', $context['drawings']->id)?->debit)
        ->toBe('700.00')
        ->and($entry->lines->firstWhere('account_id', $context['fixed_assets']->id)?->credit)
        ->toBe('700.00');
});

it('records an optional real owner party on the equity line', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context, [
        'party_id' => $context['party']->id,
    ]);

    $entry = $transaction->journalEntry()->with('lines')->firstOrFail();

    expect($transaction->party_id)->toBe($context['party']->id)
        ->and($entry->lines->firstWhere('account_id', $context['capital']->id)?->party_id)
        ->toBe($context['party']->id);
});

it('rejects cash capital without a treasury account', function () {
    $context = capitalContext();

    expect(fn () => postCapitalTransaction($context, [
        'treasury_account_id' => null,
    ]))->toThrow(DomainException::class);
});

it('rejects non-cash capital without an asset account', function () {
    $context = capitalContext();

    expect(fn () => postCapitalTransaction($context, [
        'settlement_type' => 'non_cash',
        'treasury_account_id' => null,
    ]))->toThrow(DomainException::class);
});

it('rejects a non-current asset account with the wrong nature', function () {
    $context = capitalContext();

    expect(fn () => postCapitalTransaction($context, [
        'settlement_type' => 'non_cash',
        'treasury_account_id' => null,
        'asset_account_id' => $context['expense']->id,
    ]))->toThrow(DomainException::class);
});

it('is idempotent for the same capital token', function () {
    $context = capitalContext();
    $token = (string) Str::uuid();
    $first = postCapitalTransaction($context, [], $token);
    $second = postCapitalTransaction($context, [], $token);

    expect($second->id)->toBe($first->id)
        ->and(CapitalTransaction::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('source_type', $first->getMorphClass())
            ->where('source_id', $first->id)
            ->count())->toBe(1);
});

it('does not allow editing or deleting a capital transaction', function () {
    $context = capitalContext();
    $transaction = postCapitalTransaction($context);

    expect(fn () => $transaction->update(['description' => 'تغییر']))
        ->toThrow(DomainException::class)
        ->and(fn () => $transaction->delete())
        ->toThrow(DomainException::class);
});

it('renders and stores capital transactions from the HTTP interface', function () {
    $context = capitalContext();

    $this->actingAs($context['manager'])
        ->get(route('capital-transactions.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Capital')
            ->has('treasury_accounts')
            ->has('asset_accounts')
            ->has('transactions'));

    $this->actingAs($context['manager'])
        ->post(route('capital-transactions.store'), [
            'submission_token' => (string) Str::uuid(),
            'transaction_date' => $context['fiscal_year']->starts_on->toDateString(),
            'kind' => 'contribution',
            'settlement_type' => 'cash',
            'treasury_account_id' => $context['bank']->id,
            'party_id' => $context['party']->id,
            'amount' => '1500.00',
            'reference' => 'HTTP-CAPITAL',
            'description' => 'آورده از رابط',
        ])
        ->assertRedirect(route('capital-transactions.index'))
        ->assertSessionHasNoErrors();

    expect(CapitalTransaction::query()->count())->toBe(1)
        ->and(CapitalTransaction::query()->firstOrFail()->reference)->toBe('HTTP-CAPITAL');
});

it('protects capital pages from cashiers', function () {
    $context = capitalContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('capital-transactions.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('capital-transactions.store'), [])
        ->assertForbidden();
});
