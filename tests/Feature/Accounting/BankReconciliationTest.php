<?php

use App\Enums\UserRole;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransfer;
use App\Models\User;
use App\Services\Treasury\BankReconciliationService;
use App\Services\Treasury\TreasuryTransferService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, branch: mixed, fiscal_year: FiscalYear, manager: User, cash: TreasuryAccount, bank: TreasuryAccount}
 */
function bankReconciliationContext(): array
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

    return compact('store', 'branch', 'fiscalYear', 'manager', 'cash', 'bank');
}

/**
 * @param  array<string, mixed>  $context
 */
function bankStatementTransfer(
    array $context,
    string $amount,
    bool $cashToBank = true,
): TreasuryTransfer {
    return app(TreasuryTransferService::class)->transfer(
        $context['store'],
        $context['branch'],
        $context['fiscalYear']->starts_on->toDateString(),
        $cashToBank ? $context['cash']->id : $context['bank']->id,
        $cashToBank ? $context['bank']->id : $context['cash']->id,
        $amount,
        null,
        'انتقال آزمایشی مغایرت',
        $context['manager'],
        (string) Str::uuid(),
    );
}

function bankStatementCsv(string $date, array $rows): UploadedFile
{
    $csv = "date,description,reference,debit,credit\n";

    foreach ($rows as $index => $row) {
        $csv .= implode(',', [
            $date,
            $row['description'] ?? 'تراکنش '.($index + 1),
            $row['reference'] ?? 'REF-'.($index + 1),
            $row['debit'] ?? '0',
            $row['credit'] ?? '0',
        ])."\n";
    }

    return UploadedFile::fake()->createWithContent('statement-'.Str::uuid().'.csv', $csv);
}

it('imports a statement and auto-matches exact bank ledger lines', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    bankStatementTransfer($context, '500.00');
    $file = bankStatementCsv($date, [[
        'description' => 'واریز نقدی به بانک',
        'reference' => 'DEP-1',
        'debit' => '500.00',
    ]]);

    $import = app(BankReconciliationService::class)->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        $file,
        '0.00',
        '500.00',
        $context['manager'],
    );
    $import->refresh()->load('lines');
    $line = $import->lines->firstOrFail();

    expect($import->total_debit)->toBe('500.00')
        ->and($import->total_credit)->toBe('0.00')
        ->and($import->status)->toBe('reconciled')
        ->and($line->status->value)->toBe('matched')
        ->and($line->match_type?->value)->toBe('auto')
        ->and($line->matched_journal_entry_line_id)->not->toBeNull();

    $summary = app(BankReconciliationService::class)->summary($import);

    expect($summary['statement']['matched_count'])->toBe(1)
        ->and($summary['statement']['unmatched_count'])->toBe(0)
        ->and($summary['gl']['closing_balance'])->toBe('500.00')
        ->and($summary['difference'])->toBe('0.00')
        ->and($summary['reconciled'])->toBeTrue();
});

it('does not mark an import reconciled when a bank ledger line is unmatched', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    bankStatementTransfer($context, '500.00');
    bankStatementTransfer($context, '100.00');
    $file = bankStatementCsv($date, [[
        'description' => 'واریز موجود در صورت',
        'debit' => '500.00',
    ]]);

    $import = app(BankReconciliationService::class)->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        $file,
        '0.00',
        '500.00',
        $context['manager'],
    );
    $summary = app(BankReconciliationService::class)->summary($import->refresh());

    expect($summary['statement']['unmatched_count'])->toBe(0)
        ->and($summary['unmatched_gl_lines'])->toHaveCount(1)
        ->and($summary['difference'])->toBe('-100.00')
        ->and($summary['reconciled'])->toBeFalse()
        ->and($import->status)->toBe('imported');
});

it('reports unmatched statement rows and the closing difference', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    bankStatementTransfer($context, '500.00');
    $file = bankStatementCsv($date, [
        ['description' => 'واریز', 'debit' => '500.00'],
        ['description' => 'واریز بدون سند', 'debit' => '123.00'],
    ]);

    $import = app(BankReconciliationService::class)->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        $file,
        '0.00',
        '623.00',
        $context['manager'],
    );
    $summary = app(BankReconciliationService::class)->summary($import);

    expect($summary['statement']['matched_count'])->toBe(1)
        ->and($summary['statement']['unmatched_count'])->toBe(1)
        ->and($summary['statement']['unmatched_debit_total'])->toBe('123.00')
        ->and($summary['difference'])->toBe('123.00')
        ->and($summary['reconciled'])->toBeFalse()
        ->and($summary['unmatched_gl_lines'])->toBe([]);
});

it('manually matches a statement row to a bank ledger line', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $transfer = bankStatementTransfer($context, '300.00');
    $glLine = $transfer->journalEntry()
        ->with('lines')
        ->firstOrFail()
        ->lines
        ->firstWhere('account_id', $context['bank']->gl_account_id);
    $statementDate = $context['fiscalYear']->starts_on->addDays(10)->toDateString();
    $file = bankStatementCsv($statementDate, [[
        'description' => 'واریز با تاریخ متفاوت',
        'debit' => '300.00',
    ]]);
    $service = app(BankReconciliationService::class);
    $import = $service->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        $file,
        null,
        null,
        $context['manager'],
    );
    $line = $import->lines()->firstOrFail();

    expect($line->status->value)->toBe('unmatched');

    $matched = $service->manualMatch($line, $glLine, $context['manager']);

    expect($matched->status->value)->toBe('matched')
        ->and($matched->match_type?->value)->toBe('manual')
        ->and($matched->matched_journal_entry_line_id)->toBe($glLine->id);
});

it('accepts statement rows with a blank description', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $file = bankStatementCsv($date, [[
        'description' => '',
        'debit' => '10.00',
    ]]);

    $import = app(BankReconciliationService::class)->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        $file,
        null,
        null,
        $context['manager'],
    );

    expect($import->lines()->firstOrFail()->description)->toBe('بدون شرح');
});

it('rejects duplicating an already imported file hash', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    $csv = "date,description,reference,debit,credit\n{$date},واریز,REF-1,10.00,0\n";
    $service = app(BankReconciliationService::class);
    $service->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        UploadedFile::fake()->createWithContent('same.csv', $csv),
        null,
        null,
        $context['manager'],
    );

    expect(fn () => $service->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        UploadedFile::fake()->createWithContent('same.csv', $csv),
        null,
        null,
        $context['manager'],
    ))->toThrow(DomainException::class);
});

it('renders and imports bank statements from the HTTP interface', function () {
    $context = bankReconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();
    bankStatementTransfer($context, '200.00');

    $this->actingAs($context['manager'])
        ->get(route('bank-reconciliation.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('treasury/BankReconciliation')
            ->has('accounts')
            ->has('imports'));

    $this->actingAs($context['manager'])
        ->post(route('bank-reconciliation.import'), [
            'treasury_account_id' => $context['bank']->id,
            'opening_balance' => '0.00',
            'closing_balance' => '200.00',
            'file' => bankStatementCsv($date, [[
                'description' => 'واریز از رابط',
                'debit' => '200.00',
            ]]),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(BankStatementImport::query()->count())->toBe(1)
        ->and(BankStatementLine::query()->count())->toBe(1)
        ->and(BankStatementLine::query()->firstOrFail()->status->value)->toBe('matched');
});

it('enforces bank reconciliation authorization in the service layer', function () {
    $context = bankReconciliationContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();
    $date = $context['fiscalYear']->starts_on->toDateString();

    expect(fn () => app(BankReconciliationService::class)->importStatement(
        $context['store'],
        $context['branch'],
        $context['bank'],
        bankStatementCsv($date, [['debit' => '10.00']]),
        null,
        null,
        $cashier,
    ))->toThrow(AuthorizationException::class);
});

it('protects bank reconciliation from cashiers', function () {
    $context = bankReconciliationContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('bank-reconciliation.index'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('bank-reconciliation.import'), [])
        ->assertForbidden();
});
