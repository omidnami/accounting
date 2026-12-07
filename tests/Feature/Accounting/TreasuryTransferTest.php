<?php

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransfer;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Services\Reporting\CashFlowReportService;
use App\Services\Treasury\TreasuryTransferService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: Branch, fiscal_year: FiscalYear, manager: User, cash: TreasuryAccount, bank: TreasuryAccount, cash_gl: Account, bank_gl: Account, sales_gl: Account}
 */
function treasuryTransferContext(): array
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
    $cash = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'cash')
        ->where('is_active', true)
        ->firstOrFail();
    $bank = TreasuryAccount::query()
        ->where('store_id', $store->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'bank')
        ->where('is_active', true)
        ->firstOrFail();
    $cashGl = Account::query()
        ->where('store_id', $store->id)
        ->where('code', '1101')
        ->firstOrFail();
    $bankGl = Account::query()
        ->where('store_id', $store->id)
        ->where('code', '1102')
        ->firstOrFail();
    $salesGl = Account::query()
        ->where('store_id', $store->id)
        ->where('code', '4101')
        ->firstOrFail();

    return compact(
        'store',
        'branch',
        'fiscalYear',
        'manager',
        'cash',
        'bank',
        'cashGl',
        'bankGl',
        'salesGl',
    );
}

/**
 * @param  array<string, mixed>  $context
 */
function postTransferIncome(array $context, string $amount): void
{
    $period = $context['fiscalYear']->periods()->firstOrFail();

    app(PostingService::class)->post([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscalYear']->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'TRF-INCOME-'.$amount,
        'entry_date' => $context['fiscalYear']->starts_on->toDateString(),
        'description' => 'درآمد نقدی آزمایشی انتقال',
        'created_by' => $context['manager']->id,
    ], [
        [
            'account_id' => $context['cashGl']->id,
            'debit' => $amount,
            'credit' => '0.00',
        ],
        [
            'account_id' => $context['salesGl']->id,
            'debit' => '0.00',
            'credit' => $amount,
        ],
    ], $context['manager']);
}

it('transfers cash to bank with one balanced internal journal entry', function () {
    $context = treasuryTransferContext();
    $date = $context['fiscalYear']->starts_on->toDateString();

    $transfer = app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $date,
        $context['cash']->id,
        $context['bank']->id,
        '500.00',
        'REF-100',
        'واریز نقدی به بانک',
        $context['manager'],
        (string) Str::uuid(),
    );

    $entry = JournalEntry::query()
        ->where('source_type', $transfer->getMorphClass())
        ->where('source_id', $transfer->id)
        ->with('lines')
        ->firstOrFail();

    expect($transfer->status)->toBe('posted')
        ->and($transfer->transfer_number)->toStartWith('TT-')
        ->and($transfer->amount)->toBe('500.00')
        ->and($transfer->journal_entry_id)->toBe($entry->id)
        ->and($entry->lines)->toHaveCount(2)
        ->and($entry->totalDebit())->toBe('500.00')
        ->and($entry->totalCredit())->toBe('500.00');

    $destinationLine = $entry->lines->firstWhere('account_id', $context['bankGl']->id);
    $sourceLine = $entry->lines->firstWhere('account_id', $context['cashGl']->id);

    expect($destinationLine->debit)->toBe('500.00')
        ->and($destinationLine->credit)->toBe('0.00')
        ->and($destinationLine->cashflow_category)->toBe('internal_transfer')
        ->and($sourceLine->debit)->toBe('0.00')
        ->and($sourceLine->credit)->toBe('500.00')
        ->and($sourceLine->cashflow_category)->toBe('internal_transfer');

    expect($destinationLine->dimensions()->count())->toBe(1)
        ->and($sourceLine->dimensions()->count())->toBe(1);
});

it('transfers bank to cash', function () {
    $context = treasuryTransferContext();

    $transfer = app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['bank']->id,
        $context['cash']->id,
        '250.00',
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    );

    $entry = $transfer->journalEntry()->with('lines')->firstOrFail();

    expect($entry->lines->firstWhere('account_id', $context['cashGl']->id)?->debit)
        ->toBe('250.00')
        ->and($entry->lines->firstWhere('account_id', $context['bankGl']->id)?->credit)
        ->toBe('250.00');
});

it('rejects transfer to the same treasury account', function () {
    $context = treasuryTransferContext();

    expect(fn () => app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $context['cash']->id,
        '100.00',
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('rejects inactive treasury accounts', function () {
    $context = treasuryTransferContext();
    TreasuryAccount::query()
        ->whereKey($context['bank']->id)
        ->update(['is_active' => false, 'is_default' => false]);

    expect(fn () => app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $context['bank']->id,
        '100.00',
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('rejects treasury accounts from another branch', function () {
    $context = treasuryTransferContext();
    $otherBranch = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'TRF-SECOND',
        'name' => 'شعبه دوم انتقال',
        'is_default' => false,
        'is_active' => true,
    ]);
    $otherBank = TreasuryAccount::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $otherBranch->id,
        'gl_account_id' => $context['bankGl']->id,
        'code' => 'BANK-SECOND',
        'name' => 'بانک شعبه دوم',
        'type' => 'bank',
        'is_default' => true,
        'is_active' => true,
    ]);

    expect(fn () => app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $otherBank->id,
        '100.00',
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('keeps internal transfers out of cash flow inflow and outflow', function () {
    $context = treasuryTransferContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    postTransferIncome($context, '1000.00');

    app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $date,
        $context['cash']->id,
        $context['bank']->id,
        '400.00',
        null,
        'انتقال داخلی',
        $context['manager'],
        (string) Str::uuid(),
    );

    $report = app(CashFlowReportService::class)->report(
        $context['store']->id,
        $date,
        $date,
        $context['branch']->id,
    );

    expect($report['opening_balance'])->toBe('0.00')
        ->and($report['inflow_total'])->toBe('1000.00')
        ->and($report['outflow_total'])->toBe('0.00')
        ->and($report['net_change'])->toBe('1000.00')
        ->and($report['closing_balance'])->toBe('1000.00')
        ->and($report['rows'][0]['inflow'])->toBe('1000.00')
        ->and($report['rows'][0]['outflow'])->toBe('0.00');
});

it('is idempotent for the same transfer token', function () {
    $context = treasuryTransferContext();
    $token = (string) Str::uuid();
    $service = app(TreasuryTransferService::class);

    $first = $service->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $context['bank']->id,
        '300.00',
        null,
        null,
        $context['manager'],
        $token,
    );
    $second = $service->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $context['bank']->id,
        '300.00',
        null,
        null,
        $context['manager'],
        $token,
    );

    expect($second->id)->toBe($first->id)
        ->and(TreasuryTransfer::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('source_type', $first->getMorphClass())
            ->where('source_id', $first->id)
            ->count())->toBe(1);
});

it('does not allow editing or deleting a transfer document', function () {
    $context = treasuryTransferContext();
    $transfer = app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['cash']->id,
        $context['bank']->id,
        '100.00',
        null,
        null,
        $context['manager'],
        (string) Str::uuid(),
    );

    expect(fn () => $transfer->update(['description' => 'تغییر']))
        ->toThrow(DomainException::class)
        ->and(fn () => $transfer->delete())
        ->toThrow(DomainException::class);
});

it('renders and stores transfers from the HTTP interface', function () {
    $context = treasuryTransferContext();

    $this->actingAs($context['manager'])
        ->get(route('treasury-transfers.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/Transfers')
            ->has('accounts')
            ->has('transfers'));

    $this->actingAs($context['manager'])
        ->post(route('treasury-transfers.store'), [
            'submission_token' => (string) Str::uuid(),
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
            'source_treasury_account_id' => $context['cash']->id,
            'destination_treasury_account_id' => $context['bank']->id,
            'amount' => '150.00',
            'reference' => 'HTTP-REF',
            'description' => 'انتقال از رابط',
        ])
        ->assertRedirect(route('treasury-transfers.index'))
        ->assertSessionHasNoErrors();

    expect(TreasuryTransfer::query()->count())->toBe(1)
        ->and(TreasuryTransfer::query()->firstOrFail()->reference)->toBe('HTTP-REF');
});

it('protects transfer pages from cashiers', function () {
    $context = treasuryTransferContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('treasury-transfers.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('treasury-transfers.store'), [])
        ->assertForbidden();
});
