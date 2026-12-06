<?php

use App\Enums\DocumentType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Models\User;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\DocumentSequenceProvisioningService;
use App\Services\Accounting\FiscalYearSetupService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{store: Store, branch: mixed, fiscal_year: FiscalYear, manager: User}
 */
function numberingContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    return [
        'store' => $store,
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
    ];
}

it('auto-creates a missing sequence and renders pattern tokens', function () {
    $context = numberingContext();
    $numbers = app(DocumentNumberService::class);

    $sequence = DocumentSequence::query()
        ->where('store_id', $context['store']->id)
        ->where('branch_id', $context['branch']->id)
        ->where('fiscal_year_id', $context['fiscal_year']->id)
        ->where('document_type', DocumentType::JournalEntry)
        ->firstOrFail();

    $sequence->update([
        'prefix' => 'DOC-',
        'pattern' => '{prefix}{branch}-{year}-{type}-{number}',
        'padding' => 4,
    ]);

    $first = $numbers->next(
        $context['store']->id,
        $context['branch']->id,
        $context['fiscal_year']->id,
        DocumentType::JournalEntry,
    );
    $second = $numbers->next(
        $context['store']->id,
        $context['branch']->id,
        $context['fiscal_year']->id,
        DocumentType::JournalEntry,
    );

    expect($first)->toBe(
        'DOC-'.$context['branch']->code.'-'.$context['fiscal_year']->title.'-journal_entry-0001',
    )->and($second)->toBe(
        'DOC-'.$context['branch']->code.'-'.$context['fiscal_year']->title.'-journal_entry-0002',
    )->and($sequence->refresh()->next_number)->toBe(3)
        ->and($sequence->last_allocated_at)->not->toBeNull();
});

it('continues numbering into the next fiscal year when reset policy is never', function () {
    $context = numberingContext();
    $sequences = app(DocumentSequenceProvisioningService::class);
    $sales = DocumentSequence::query()
        ->where('store_id', $context['store']->id)
        ->where('branch_id', $context['branch']->id)
        ->where('fiscal_year_id', $context['fiscal_year']->id)
        ->where('document_type', DocumentType::SalesInvoice)
        ->firstOrFail();

    $sales->update([
        'reset_policy' => 'never',
        'next_number' => 77,
    ]);

    $nextYear = app(FiscalYearSetupService::class)->setupJalaliYear(
        $context['store'],
        (int) $context['fiscal_year']->title + 1,
    );

    $next = $sequences->ensure(
        $context['store']->id,
        $context['branch']->id,
        $nextYear,
        DocumentType::SalesInvoice,
    );

    expect($next->next_number)->toBe(77)
        ->and($next->reset_policy)->toBe('fiscal_year');
});

it('lists and updates numbering settings with audit', function () {
    $context = numberingContext();
    $sequence = DocumentSequence::query()
        ->where('store_id', $context['store']->id)
        ->where('fiscal_year_id', $context['fiscal_year']->id)
        ->where('document_type', DocumentType::StockCount)
        ->firstOrFail();

    $this->actingAs($context['manager'])
        ->get(route('document-numbering-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/DocumentNumbering')
            ->has('sequences')
            ->where('selected_year_id', $context['fiscal_year']->id));

    $this->actingAs($context['manager'])
        ->patch(route('document-numbering-settings.update', $sequence), [
            'prefix' => 'COUNT-',
            'pattern' => '{prefix}{number}',
            'padding' => 5,
            'reset_policy' => 'never',
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($sequence->refresh()->prefix)->toBe('COUNT-')
        ->and($sequence->padding)->toBe(5)
        ->and($sequence->reset_policy)->toBe('never')
        ->and(AuditLog::query()
            ->where('auditable_type', $sequence->getMorphClass())
            ->where('auditable_id', $sequence->id)
            ->where('event', 'updated')
            ->exists())->toBeTrue();
});

it('rejects an invalid numbering pattern', function () {
    $context = numberingContext();
    $sequence = DocumentSequence::query()
        ->where('store_id', $context['store']->id)
        ->where('fiscal_year_id', $context['fiscal_year']->id)
        ->firstOrFail();

    $this->actingAs($context['manager'])
        ->patch(route('document-numbering-settings.update', $sequence), [
            'prefix' => 'X-',
            'pattern' => '{prefix}-{unknown}-{number}',
            'padding' => 6,
            'reset_policy' => 'fiscal_year',
            'is_active' => true,
        ])
        ->assertSessionHasErrors('pattern');
});
