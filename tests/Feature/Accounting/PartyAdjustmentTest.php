<?php

use App\Enums\PartyAdjustmentEffect;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\PartyAdjustment;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Services\Parties\PartyAdjustmentService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, fiscal_year: FiscalYear, manager: User, customer_party: Party, customer: Customer, supplier_party: Party, supplier: Supplier, ar: Account, ap: Account, sales: Account, expense: Account, cash: Account}
 */
function partyAdjustmentContext(): array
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
    $customerParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'ADJ-CUSTOMER',
        'name' => 'مشتری تعدیل',
        'is_active' => true,
    ]);
    $customer = Customer::query()->create([
        'party_id' => $customerParty->id,
        'credit_limit' => 10_000_000,
        'is_active' => true,
    ]);
    $supplierParty = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'ADJ-SUPPLIER',
        'name' => 'تأمین‌کننده تعدیل',
        'is_active' => true,
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $supplierParty->id,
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
        'customer_party' => $customerParty,
        'customer' => $customer,
        'supplier_party' => $supplierParty,
        'supplier' => $supplier,
        'ar' => $account('1103'),
        'ap' => $account('2101'),
        'customer_advances' => $account('2105'),
        'sales' => $account('4101'),
        'expense' => $account('5105'),
        'cash' => $account('1101'),
    ];
}

/**
 * @param  array<string, mixed>  $context
 */
function postPartyBalance(array $context, Account $control, Account $counter, int $partyId, string $amount, string $suffix): void
{
    $period = $context['fiscal_year']->periods()->firstOrFail();
    $isReceivable = $control->code === '1103';

    app(PostingService::class)->post([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscal_year']->id,
        'accounting_period_id' => $period->id,
        'entry_number' => 'PARTY-ADJ-'.$suffix,
        'entry_date' => $context['fiscal_year']->starts_on->toDateString(),
        'description' => 'مانده اولیه تعدیل',
        'created_by' => $context['manager']->id,
    ], [
        [
            'account_id' => $control->id,
            'party_id' => $partyId,
            'debit' => $isReceivable ? $amount : '0.00',
            'credit' => $isReceivable ? '0.00' : $amount,
        ],
        [
            'account_id' => $counter->id,
            'debit' => $isReceivable ? '0.00' : $amount,
            'credit' => $isReceivable ? $amount : '0.00',
        ],
    ], $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function postPartyAdjustment(
    array $context,
    string $effect,
    string|int|float $amount,
    ?string $token = null,
): PartyAdjustment {
    $isReceivable = in_array($effect, [
        PartyAdjustmentEffect::IncreaseReceivable->value,
        PartyAdjustmentEffect::DecreaseReceivable->value,
    ], true);
    $gl = $context['expense'];
    $party = $isReceivable ? $context['customer_party'] : $context['supplier_party'];

    return app(PartyAdjustmentService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        $party->id,
        $effect,
        $gl->id,
        $amount,
        'دلیل تعدیل آزمایشی',
        $context['manager'],
        $token ?? (string) Str::uuid(),
    );
}

it('increases receivable with a balanced party adjustment', function () {
    $context = partyAdjustmentContext();
    $adjustment = postPartyAdjustment($context, 'increase_receivable', '500.00');
    $entry = $adjustment->journalEntry()->with('lines')->firstOrFail();
    $arLine = $entry->lines->firstWhere('account_id', $context['ar']->id);
    $glLine = $entry->lines->firstWhere('account_id', $context['expense']->id);

    expect($adjustment->document_number)->toStartWith('ADJ-')
        ->and($adjustment->effect)->toBe(PartyAdjustmentEffect::IncreaseReceivable)
        ->and($adjustment->status)->toBe('posted')
        ->and($adjustment->journal_entry_id)->toBe($entry->id)
        ->and($arLine->debit)->toBe('500.00')
        ->and($arLine->party_id)->toBe($context['customer_party']->id)
        ->and($glLine->credit)->toBe('500.00')
        ->and($entry->totalDebit())->toBe('500.00')
        ->and($entry->totalCredit())->toBe('500.00');
});

it('allows party-required clearing accounts with party attribution', function () {
    $context = partyAdjustmentContext();
    $adjustment = app(PartyAdjustmentService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        $context['customer_party']->id,
        'increase_receivable',
        $context['customer_advances']->id,
        '700.00',
        'انتقال بستانکاری مشتری به پیش‌دریافت',
        $context['manager'],
        (string) Str::uuid(),
    );
    $entry = $adjustment->journalEntry()->with('lines')->firstOrFail();
    $advanceLine = $entry->lines->firstWhere('account_id', $context['customer_advances']->id);
    $available = app(PartyAdjustmentService::class)->availableGlAccounts($context['store']);

    expect($advanceLine)->not->toBeNull()
        ->and($advanceLine->credit)->toBe('700.00')
        ->and($advanceLine->party_id)->toBe($context['customer_party']->id)
        ->and($advanceLine->dimensions()->exists())->toBeTrue()
        ->and($available->pluck('id')->contains($context['customer_advances']->id))->toBeTrue();
});

it('decreases receivable only within the existing branch balance', function () {
    $context = partyAdjustmentContext();
    postPartyBalance($context, $context['ar'], $context['sales'], $context['customer_party']->id, '1000.00', 'AR-1');
    $adjustment = postPartyAdjustment($context, 'decrease_receivable', '400.00');
    $entry = $adjustment->journalEntry()->with('lines')->firstOrFail();

    expect($entry->lines->firstWhere('account_id', $context['ar']->id)?->credit)->toBe('400.00')
        ->and($entry->lines->firstWhere('account_id', $context['expense']->id)?->debit)->toBe('400.00')
        ->and(app(PartyAdjustmentService::class)->availableGlAccounts($context['store']))
        ->not->toContain(fn (array $account): bool => $account['id'] === $context['cash']->id);
});

it('increases and decreases payable within the existing balance', function () {
    $context = partyAdjustmentContext();
    postPartyBalance($context, $context['ap'], $context['expense'], $context['supplier_party']->id, '900.00', 'AP-1');
    $increase = postPartyAdjustment($context, 'increase_payable', '100.00');
    $decrease = postPartyAdjustment($context, 'decrease_payable', '200.00');

    $increaseEntry = $increase->journalEntry()->with('lines')->firstOrFail();
    $decreaseEntry = $decrease->journalEntry()->with('lines')->firstOrFail();

    expect($increaseEntry->lines->firstWhere('account_id', $context['ap']->id)?->credit)->toBe('100.00')
        ->and($decreaseEntry->lines->firstWhere('account_id', $context['ap']->id)?->debit)->toBe('200.00')
        ->and($decreaseEntry->lines->firstWhere('account_id', $context['expense']->id)?->credit)->toBe('200.00');
});

it('rejects a decrease beyond the party balance', function () {
    $context = partyAdjustmentContext();
    postPartyBalance($context, $context['ar'], $context['sales'], $context['customer_party']->id, '100.00', 'AR-SMALL');

    expect(fn () => postPartyAdjustment($context, 'decrease_receivable', '100.01'))
        ->toThrow(DomainException::class);
});

it('rejects control accounts as the adjustment GL account', function () {
    $context = partyAdjustmentContext();

    expect(fn () => app(PartyAdjustmentService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        $context['customer_party']->id,
        'increase_receivable',
        $context['cash']->id,
        '100.00',
        'دلیل تعدیل',
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('rejects a party without the required customer or supplier role', function () {
    $context = partyAdjustmentContext();

    expect(fn () => app(PartyAdjustmentService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscal_year']->starts_on->toDateString(),
        $context['supplier_party']->id,
        'increase_receivable',
        $context['expense']->id,
        '100.00',
        'دلیل تعدیل',
        $context['manager'],
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);
});

it('is idempotent for the same adjustment token', function () {
    $context = partyAdjustmentContext();
    $token = (string) Str::uuid();
    $first = postPartyAdjustment($context, 'increase_receivable', '100.00', $token);
    $second = postPartyAdjustment($context, 'increase_receivable', '100.00', $token);

    expect($second->id)->toBe($first->id)
        ->and(PartyAdjustment::query()->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('source_type', $first->getMorphClass())
            ->where('source_id', $first->id)
            ->count())->toBe(1);
});

it('reverses a party adjustment with a linked reversal entry', function () {
    $context = partyAdjustmentContext();
    postPartyBalance($context, $context['ar'], $context['sales'], $context['customer_party']->id, '1000.00', 'AR-REV');
    $adjustment = postPartyAdjustment($context, 'decrease_receivable', '250.00');
    $original = $adjustment->journalEntry()->firstOrFail();
    $reversed = app(PartyAdjustmentService::class)->reverse(
        $adjustment,
        'ابطال آزمایشی تعدیل',
        $context['manager'],
    );
    $reversalEntry = $reversed->reversalEntry()->with('lines')->firstOrFail();

    expect($reversed->status)->toBe('reversed')
        ->and($reversed->reversal_entry_id)->not->toBeNull()
        ->and($reversalEntry->reversal_of_id)->toBe($original->id)
        ->and($reversalEntry->lines->firstWhere('account_id', $context['ar']->id)?->debit)->toBe('250.00');
});

it('does not allow editing or deleting a party adjustment', function () {
    $context = partyAdjustmentContext();
    $adjustment = postPartyAdjustment($context, 'increase_receivable', '100.00');

    expect(fn () => $adjustment->update(['reason' => 'تغییر']))
        ->toThrow(DomainException::class)
        ->and(fn () => $adjustment->delete())
        ->toThrow(DomainException::class);
});

it('renders and stores party adjustments from the HTTP interface', function () {
    $context = partyAdjustmentContext();

    $this->actingAs($context['manager'])
        ->get(route('party-adjustments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('parties/Adjustments')
            ->has('parties')
            ->has('gl_accounts')
            ->has('effects'));

    $this->actingAs($context['manager'])
        ->post(route('party-adjustments.store'), [
            'submission_token' => (string) Str::uuid(),
            'adjustment_date' => $context['fiscal_year']->starts_on->toDateString(),
            'party_id' => $context['customer_party']->id,
            'effect' => 'increase_receivable',
            'gl_account_id' => $context['expense']->id,
            'amount' => '75.00',
            'reason' => 'تعدیل از رابط',
        ])
        ->assertRedirect(route('party-adjustments.index'))
        ->assertSessionHasNoErrors();

    $adjustment = PartyAdjustment::query()->firstOrFail();

    $this->actingAs($context['manager'])
        ->post(route('party-adjustments.reverse', $adjustment), [
            'reason' => 'ابطال از رابط',
        ])
        ->assertRedirect(route('party-adjustments.index'))
        ->assertSessionHasNoErrors();

    expect($adjustment->refresh()->status)->toBe('reversed')
        ->and($adjustment->reversal_entry_id)->not->toBeNull();
});

it('protects party adjustments from cashiers', function () {
    $context = partyAdjustmentContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('party-adjustments.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('party-adjustments.store'), [])
        ->assertForbidden();
});
