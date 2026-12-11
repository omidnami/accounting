<?php

namespace App\Services\Accounting;

use App\Enums\AccountingPeriodStatus;
use App\Enums\DocumentType;
use App\Enums\FiscalYearStatus;
use App\Enums\JournalEntryKind;
use App\Enums\JournalEntryStatus;
use App\Models\AccountingPeriod;
use App\Models\AccountMapping;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Party;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\Contracts\PostingAuthorizationContext;
use App\Services\Parties\PartySnapshotService;
use App\Services\Treasury\TreasuryNegativeBalanceGuard;
use App\Support\Decimal;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class PostingService
{
    public function __construct(
        private readonly DocumentNumberService $documentNumbers,
        private readonly PartySnapshotService $partySnapshots,
        private readonly CurrencyService $currencies,
        private readonly DimensionService $dimensions,
        private readonly SettingService $settings,
        private readonly TreasuryNegativeBalanceGuard $treasuryBalances,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createDraft(array $attributes, array $lines): JournalEntry
    {
        return DB::transaction(function () use ($attributes, $lines): JournalEntry {
            unset($attributes['status'], $attributes['posted_at']);

            if (empty($attributes['entry_number'])) {
                $attributes['entry_number'] = $this->documentNumbers->next(
                    (int) $attributes['store_id'],
                    (int) $attributes['branch_id'],
                    (int) $attributes['fiscal_year_id'],
                    DocumentType::JournalEntry,
                );
            }

            $store = Store::query()->findOrFail((int) $attributes['store_id']);
            $baseCurrency = $this->currencies->baseCurrency($store);

            $attributes['currency_id'] = $attributes['currency_id'] ?? $baseCurrency->id;
            $activePackVersion = $this->activePackVersion($store);
            $attributes['exchange_rate_snapshot'] = Decimal::normalize(
                $attributes['exchange_rate_snapshot'] ?? 1,
                CurrencyService::RATE_SCALE,
            );

            if (Decimal::compare($attributes['exchange_rate_snapshot'], '1', CurrencyService::RATE_SCALE) !== 0
                && ! Decimal::isPositive($attributes['exchange_rate_snapshot'])) {
                throw new DomainException('نرخ تسعیر سند باید بزرگ‌تر از صفر باشد.');
            }

            $entry = JournalEntry::query()->create($attributes);

            foreach (array_values($lines) as $index => $line) {
                $requestedDimensions = $line['dimensions'] ?? [];
                $mappingKey = $line['mapping_key_snapshot']
                    ?? $line['mapping_key']
                    ?? $this->mappingKeyForAccount((int) $store->id, (int) ($line['account_id'] ?? 0));
                $linePackVersion = $line['account_pack_version_snapshot'] ?? $activePackVersion;
                unset($line['dimensions'], $line['mapping_key']);

                $hasOriginalAmounts = array_key_exists('original_debit', $line)
                    || array_key_exists('original_credit', $line);
                $originalDebit = Decimal::normalize($line['original_debit'] ?? $line['debit'] ?? 0, CurrencyService::ORIGINAL_SCALE);
                $originalCredit = Decimal::normalize($line['original_credit'] ?? $line['credit'] ?? 0, CurrencyService::ORIGINAL_SCALE);

                if (Decimal::compare($attributes['exchange_rate_snapshot'], '1', CurrencyService::RATE_SCALE) !== 0) {
                    if ($hasOriginalAmounts) {
                        $line['debit'] = Decimal::multiply($originalDebit, $attributes['exchange_rate_snapshot'], Decimal::MONEY_SCALE);
                        $line['credit'] = Decimal::multiply($originalCredit, $attributes['exchange_rate_snapshot'], Decimal::MONEY_SCALE);
                    } else {
                        $originalDebit = Decimal::divide($line['debit'] ?? 0, $attributes['exchange_rate_snapshot'], CurrencyService::ORIGINAL_SCALE);
                        $originalCredit = Decimal::divide($line['credit'] ?? 0, $attributes['exchange_rate_snapshot'], CurrencyService::ORIGINAL_SCALE);
                    }
                }

                $createdLine = $entry->lines()->create([
                    ...$line,
                    'original_debit' => $originalDebit,
                    'original_credit' => $originalCredit,
                    'mapping_key_snapshot' => $mappingKey,
                    'account_pack_version_snapshot' => $linePackVersion,
                    'sort_order' => $line['sort_order'] ?? $index + 1,
                ]);

                $this->dimensions->attachRequested($createdLine, is_array($requestedDimensions) ? $requestedDimensions : [], $store);
                $this->attachContextDimensions($createdLine, $attributes, $store);
                $this->dimensions->syncLine($createdLine);
                $this->dimensions->enforceLine($createdLine, $store, $entry->entry_date->toDateString());
            }

            $entry->assertBalanced();

            return $entry->refresh()->load('lines');
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function post(array $attributes, array $lines, User $approver, ?PostingAuthorizationContext $posContext = null): JournalEntry
    {
        return DB::transaction(function () use ($attributes, $lines, $approver, $posContext): JournalEntry {
            $entry = $this->createDraft($attributes, $lines);

            return $this->approveAndPost($entry, $approver, $posContext);
        }, attempts: 3);
    }

    public function approveAndPost(JournalEntry $entry, User $approver, ?PostingAuthorizationContext $posContext = null): JournalEntry
    {
        if (! $approver->canApproveJournalEntries() && ! $posContext?->allows($entry, $approver)) {
            throw new AuthorizationException('تأیید و ثبت سند فقط برای مدیر و حسابدار مجاز است.');
        }

        return DB::transaction(function () use ($entry, $approver, $posContext): JournalEntry {
            $entry->loadMissing(['accountingPeriod', 'fiscalYear']);

            if (! $entry->accountingPeriod || ! $entry->fiscalYear) {
                throw new DomainException('برای ثبت سند، دوره و سال مالی الزامی هستند.');
            }

            $fiscalYear = FiscalYear::query()
                ->whereKey($entry->fiscal_year_id)
                ->lockForUpdate()
                ->first();
            $period = AccountingPeriod::query()
                ->whereKey($entry->accounting_period_id)
                ->lockForUpdate()
                ->first();

            if (! $period || $period->status !== AccountingPeriodStatus::Open) {
                throw new DomainException('ثبت سند در دوره بسته یا نیمه‌بسته مجاز نیست.');
            }

            if (! $fiscalYear || $fiscalYear->status !== FiscalYearStatus::Open) {
                throw new DomainException('ثبت سند در سال مالی غیرفعال مجاز نیست.');
            }

            $store = Store::query()->findOrFail($entry->store_id);
            $lines = $entry->lines()->get();

            $this->treasuryBalances->assertAllowed($entry, $lines);

            foreach ($lines as $line) {
                $this->dimensions->syncLine($line);
                $this->dimensions->enforceLine($line, $store, $entry->entry_date->toDateString());
            }

            $this->capturePartySnapshots($entry);

            return $entry->finalizePosting($approver, $posContext);
        }, attempts: 3);
    }

    private function mappingKeyForAccount(int $storeId, int $accountId): ?string
    {
        if ($accountId <= 0) {
            return null;
        }

        $key = AccountMapping::query()
            ->where('store_id', $storeId)
            ->where('account_id', $accountId)
            ->where('is_active', true)
            ->orderBy('mapping_key')
            ->value('mapping_key');

        return is_string($key) ? $key : null;
    }

    private function activePackVersion(Store $store): ?string
    {
        $storePack = StoreAccountPack::query()
            ->with('pack')
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->latest('applied_at')
            ->first();

        return $storePack?->pack?->version;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function attachContextDimensions(JournalEntryLine $line, array $attributes, Store $store): void
    {
        try {
            $warehouseId = (int) ($attributes['warehouse_id'] ?? 0);

            if ($warehouseId > 0) {
                $warehouse = Warehouse::query()
                    ->whereKey($warehouseId)
                    ->where('store_id', $store->id)
                    ->first();

                if ($warehouse) {
                    $inventoryId = $this->settings->defaultAccountId('inventory', $store->id);
                    $cogsId = $this->settings->defaultAccountId('cogs', $store->id);

                    if (in_array((int) $line->account_id, [$inventoryId, $cogsId], true)) {
                        $this->dimensions->attach(
                            $line,
                            $this->dimensions->type('warehouse'),
                            $this->dimensions->warehouseValue($store, $warehouse),
                        );
                    }
                }
            }

            $treasuryAccountId = (int) ($attributes['treasury_account_id'] ?? 0);

            if ($treasuryAccountId > 0) {
                $treasury = TreasuryAccount::query()
                    ->whereKey($treasuryAccountId)
                    ->where('store_id', $store->id)
                    ->first();

                if ($treasury && (int) $treasury->gl_account_id === (int) $line->account_id) {
                    $this->dimensions->attach(
                        $line,
                        $this->dimensions->type('treasury_account'),
                        $this->dimensions->treasuryValue($store, $treasury),
                    );
                }
            }
        } catch (DomainException) {
            // Dimension types are optional during partial installs/tests.
        }
    }

    private function capturePartySnapshots(JournalEntry $entry): void
    {
        $lines = $entry->lines()->whereNotNull('party_id')->get();
        $partyIds = $lines->pluck('party_id')->unique()->values();

        if ($partyIds->isEmpty()) {
            return;
        }

        $parties = Party::query()->whereIn('id', $partyIds)->get()->keyBy('id');

        foreach ($lines as $line) {
            if ($line->party_snapshot !== null) {
                continue;
            }

            $party = $parties->get($line->party_id);

            if ($party === null || (int) $party->store_id !== (int) $entry->store_id) {
                throw new DomainException('طرف‌حساب ردیف سند باید معتبر و متعلق به فروشگاه سند باشد.');
            }

            $line->forceFill([
                'party_snapshot' => $this->partySnapshots->capture($party),
            ])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function postReversal(
        JournalEntry $original,
        User $approver,
        array $attributes = [],
    ): JournalEntry {
        if (! $approver->canApproveJournalEntries()) {
            throw new AuthorizationException('ثبت سند معکوس فقط برای مدیر و حسابدار مجاز است.');
        }

        return DB::transaction(function () use ($original, $approver, $attributes): JournalEntry {
            $lockedOriginal = JournalEntry::query()
                ->whereKey($original->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOriginal->status !== JournalEntryStatus::Posted) {
                throw new DomainException('فقط سند ثبت‌شده قابل معکوس‌سازی است.');
            }

            $existing = $lockedOriginal->reversal()->lockForUpdate()->first();

            if ($existing) {
                return $existing->load('lines');
            }

            $lines = $lockedOriginal->lines()
                ->with('dimensions')
                ->orderBy('sort_order')
                ->get()
                ->map(fn (JournalEntryLine $line): array => [
                    'account_id' => $line->account_id,
                    'party_id' => $line->party_id,
                    'party_snapshot' => $line->party_snapshot,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'original_debit' => $line->original_credit ?? $line->credit,
                    'original_credit' => $line->original_debit ?? $line->debit,
                    'mapping_key_snapshot' => $line->mapping_key_snapshot,
                    'account_pack_version_snapshot' => $line->account_pack_version_snapshot,
                    'description' => $line->description,
                    'cashflow_category' => $line->cashflow_category,
                    'dimensions' => $line->dimensions->map(fn ($dimension): array => [
                        'dimension_type_id' => $dimension->dimension_type_id,
                        'dimension_value_id' => $dimension->dimension_value_id,
                    ])->values()->all(),
                ])
                ->all();

            if ($lines === []) {
                throw new DomainException('سند اصلی برای معکوس‌سازی ردیف ندارد.');
            }

            $attributes = [
                ...$attributes,
                'store_id' => $lockedOriginal->store_id,
                'branch_id' => $lockedOriginal->branch_id,
                'fiscal_year_id' => $lockedOriginal->fiscal_year_id,
                'accounting_period_id' => $lockedOriginal->accounting_period_id,
                'entry_kind' => JournalEntryKind::Reversal,
                'entry_date' => $lockedOriginal->entry_date->toDateString(),
                'description' => $attributes['description'] ?? "ابطال سند {$lockedOriginal->entry_number}",
                'currency_id' => $lockedOriginal->currency_id,
                'exchange_rate_snapshot' => $lockedOriginal->exchange_rate_snapshot,
                'reversal_of_id' => $lockedOriginal->id,
                'source_type' => $lockedOriginal->source_type,
                'source_id' => $lockedOriginal->source_id,
                'created_by' => $attributes['created_by'] ?? $approver->id,
            ];

            return $this->post($attributes, $lines, $approver);
        }, attempts: 3);
    }
}
