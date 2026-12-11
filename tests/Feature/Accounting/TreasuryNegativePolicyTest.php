<?php

use App\Enums\JournalEntryKind;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\Store;
use App\Models\User;
use App\Services\Accounting\PostingService;
use App\Support\Decimal;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;

/**
 * @return array{
 *     store: Store, branch: Branch, fiscal_year: FiscalYear, period_id: int,
 *     manager: User, cash: Account, bank: Account, capital: Account
 * }
 */
function treasuryNegativePolicyContext(): array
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
    $period = $fiscalYear->periods()->orderBy('starts_on')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $account = fn (string $code): Account => Account::query()
        ->where('store_id', $store->id)
        ->where('code', $code)
        ->firstOrFail();
    $branch->update([
        'allow_negative_cash' => false,
        'allow_negative_bank' => false,
    ]);

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'period_id' => $period->id,
        'manager' => $manager,
        'cash' => $account('1101'),
        'bank' => $account('1102'),
        'capital' => $account('3101'),
    ];
}

/**
 * @param  array<string, mixed>  $context
 */
function postNegativePolicyEntry(
    array $context,
    int $debitAccountId,
    int $creditAccountId,
    string $amount,
    string $description,
): void {
    app(PostingService::class)->post([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'fiscal_year_id' => $context['fiscal_year']->id,
        'accounting_period_id' => $context['period_id'],
        'entry_kind' => JournalEntryKind::Manual,
        'entry_date' => $context['fiscal_year']->starts_on->toDateString(),
        'description' => $description,
        'created_by' => $context['manager']->id,
    ], [
        [
            'account_id' => $debitAccountId,
            'debit' => $amount,
            'credit' => '0.00',
        ],
        [
            'account_id' => $creditAccountId,
            'debit' => '0.00',
            'credit' => $amount,
        ],
    ], $context['manager']);
}

/**
 * @param  array<string, mixed>  $context
 */
function treasuryGlBalance(array $context, int $accountId): string
{
    $totals = JournalEntryLine::query()
        ->where('account_id', $accountId)
        ->whereHas('journalEntry', fn ($query) => $query
            ->posted()
            ->where('store_id', $context['store']->id)
            ->where('branch_id', $context['branch']->id))
        ->selectRaw('COALESCE(SUM(debit), 0) as debit_total, COALESCE(SUM(credit), 0) as credit_total')
        ->first();

    return Decimal::subtract(
        $totals?->debit_total ?? '0.00',
        $totals?->credit_total ?? '0.00',
        Decimal::MONEY_SCALE,
    );
}

it('blocks cash from becoming negative when the policy is off', function () {
    $context = treasuryNegativePolicyContext();
    postNegativePolicyEntry($context, $context['cash']->id, $context['capital']->id, '100.00', 'موجودی اولیه صندوق');

    expect(fn () => postNegativePolicyEntry(
        $context,
        $context['capital']->id,
        $context['cash']->id,
        '150.00',
        'خروج بیش از موجودی صندوق',
    ))->toThrow(DomainException::class);

    expect(treasuryGlBalance($context, $context['cash']->id))->toBe('100.00');

    $context['branch']->update(['allow_negative_cash' => true]);
    postNegativePolicyEntry(
        $context,
        $context['capital']->id,
        $context['cash']->id,
        '150.00',
        'خروج با اجازهٔ منفی',
    );

    expect(treasuryGlBalance($context, $context['cash']->id))->toBe('-50.00');
});

it('keeps cash and bank negative policies independent', function () {
    $context = treasuryNegativePolicyContext();
    $context['branch']->update([
        'allow_negative_cash' => true,
        'allow_negative_bank' => false,
    ]);
    postNegativePolicyEntry($context, $context['bank']->id, $context['capital']->id, '50.00', 'موجودی اولیه بانک');

    expect(fn () => postNegativePolicyEntry(
        $context,
        $context['capital']->id,
        $context['bank']->id,
        '100.00',
        'خروج بیش از موجودی بانک',
    ))->toThrow(DomainException::class);

    expect(treasuryGlBalance($context, $context['bank']->id))->toBe('50.00');

    $context['branch']->update(['allow_negative_bank' => true]);
    postNegativePolicyEntry(
        $context,
        $context['capital']->id,
        $context['bank']->id,
        '100.00',
        'خروج بانکی با اجازهٔ منفی',
    );

    expect(treasuryGlBalance($context, $context['bank']->id))->toBe('-50.00');
});
