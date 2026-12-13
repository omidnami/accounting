<?php

namespace App\Services\Accounting;

use App\Enums\AccountType;
use App\Enums\BranchOpeningStatus;
use App\Enums\InventoryDirection;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryKind;
use App\Models\Account;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\InventoryMovement;
use App\Models\InventoryOpening;
use App\Models\JournalEntry;
use App\Models\OpeningBatch;
use App\Models\Product;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogService;
use App\Services\Inventory\InventoryService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class OpeningBatchService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly InventoryService $inventory,
        private readonly SettingService $settings,
        private readonly DimensionService $dimensions,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function post(
        Store $store,
        Branch $branch,
        FiscalYear $fiscalYear,
        string $openingDate,
        array $lines,
        User $actor,
        string $idempotencyKey,
        ?string $notes = null,
        string $scope = 'fiscal_year',
    ): OpeningBatch {
        $openingDate = CarbonImmutable::parse($openingDate)->toDateString();
        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'opening_date' => $openingDate,
            'opening_scope' => $scope,
            'lines' => $lines,
        ];
        $requestHash = IdempotencyHasher::hash('opening.batch', $payload);

        return DB::transaction(function () use (
            $store,
            $branch,
            $fiscalYear,
            $openingDate,
            $lines,
            $actor,
            $idempotencyKey,
            $requestHash,
            $notes,
            $scope,
        ): OpeningBatch {
            // Serialize opening posts per store so two concurrent requests
            // cannot both pass the "no prior opening" check.
            Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();

            $existing = OpeningBatch::query()
                ->where('store_id', $store->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new DomainException('کلید تکرارپذیری Opening با درخواست متفاوت استفاده شده است.');
                }

                return $existing;
            }

            $this->assertCanOpen($store, $branch, $fiscalYear, $openingDate, $scope, $lines);
            app(FiscalYearSetupService::class)->ensureSequences($fiscalYear);

            $batch = OpeningBatch::query()->create([
                'store_id' => $store->id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'opening_scope' => $scope,
                'scope_key' => $this->scopeKey($fiscalYear, $scope, $lines),
                'opening_date' => $openingDate,
                'status' => 'draft',
                'notes' => $notes,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'created_by' => $actor->id,
            ]);

            $jeLines = [];
            $totalDebit = '0.00';
            $totalCredit = '0.00';

            foreach ($lines as $index => $line) {
                $normalized = $this->normalizeLine($store, $branch, $batch, $line, $index);
                $batch->lines()->create($normalized['model']);
                $jeLines[] = $normalized['je'];
                $totalDebit = Decimal::add($totalDebit, $normalized['model']['debit'], 2);
                $totalCredit = Decimal::add($totalCredit, $normalized['model']['credit'], 2);
            }

            if ($jeLines === [] || Decimal::compare($totalDebit, $totalCredit, 2) !== 0) {
                throw new DomainException('سند افتتاحیه باید حداقل یک ردیف و جمع بدهکار و بستانکار برابر داشته باشد.');
            }

            $entry = $this->posting->post([
                'store_id' => $store->id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'accounting_period_id' => $this->periodId($store, $fiscalYear, $openingDate),
                'entry_kind' => JournalEntryKind::Opening,
                'entry_date' => $openingDate,
                'description' => 'سند افتتاحیهٔ واحد',
                'source_type' => $batch->getMorphClass(),
                'source_id' => $batch->id,
                'created_by' => $actor->id,
            ], $jeLines, $actor);

            $batch->forceFill([
                'journal_entry_id' => $entry->id,
                'status' => 'posted',
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ])->save();

            if ($scope === 'branch_inception') {
                $branch->forceFill([
                    'opening_status' => BranchOpeningStatus::Posted,
                ])->save();
            }

            $this->audit->record('opening_batch_posted', $batch, [], [
                'status' => 'posted',
                'scope' => $scope,
                'journal_entry_id' => $entry->id,
            ], 'ثبت افتتاحیهٔ واحد');

            return $batch->refresh()->load('lines');
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{model: array<string, mixed>, je: array<string, mixed>}
     */
    private function normalizeLine(
        Store $store,
        Branch $branch,
        OpeningBatch $batch,
        array $line,
        int $index,
    ): array {
        $type = (string) ($line['type'] ?? 'gl');
        $description = isset($line['description']) ? trim((string) $line['description']) : null;
        $debit = Decimal::normalize($line['debit'] ?? 0, 2);
        $credit = Decimal::normalize($line['credit'] ?? 0, 2);

        $model = [
            'opening_batch_id' => $batch->id,
            'line_type' => $type,
            'account_id' => null,
            'party_id' => null,
            'treasury_account_id' => null,
            'warehouse_id' => null,
            'product_id' => null,
            'quantity' => null,
            'unit_cost' => null,
            'debit' => $debit,
            'credit' => $credit,
            'description' => $description,
        ];
        $dimensions = [];

        if ($type === 'inventory') {
            $warehouse = Warehouse::query()
                ->whereKey((int) ($line['warehouse_id'] ?? 0))
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->first();

            $product = Product::query()->whereKey((int) ($line['product_id'] ?? 0))->first();
            $quantity = Decimal::normalize($line['quantity'] ?? 0, Decimal::QUANTITY_SCALE);
            $unitCost = Decimal::normalize($line['unit_cost'] ?? 0, Decimal::UNIT_COST_SCALE);

            if (! $warehouse || ! $product || ! Decimal::isPositive($quantity) || ! Decimal::isPositive($unitCost)) {
                throw new DomainException('ردیف موجودی افتتاحیه معتبر نیست.');
            }

            if ($product->track_batches || $product->track_serials) {
                throw new DomainException('برای کالای سریال/لات‌دار از صفحهٔ موجودی افتتاحیه استفاده کنید.');
            }

            $totalCost = Decimal::multiply($quantity, $unitCost, Decimal::MONEY_SCALE);
            $accountId = $this->settings->defaultAccountId('inventory', $store->id);

            $this->inventory->receive(
                warehouseId: $warehouse->id,
                productId: $product->id,
                quantity: $quantity,
                unitCost: $unitCost,
                movementDate: $batch->opening_date->toDateString(),
                idempotencyKey: "opening-batch:{$batch->id}:item:{$index}",
                movementType: InventoryMovementType::Opening,
                source: $batch,
                createdBy: $batch->created_by,
                description: 'موجودی افتتاحیهٔ واحد',
            );

            $model['account_id'] = $accountId;
            $model['warehouse_id'] = $warehouse->id;
            $model['product_id'] = $product->id;
            $model['quantity'] = $quantity;
            $model['unit_cost'] = $unitCost;
            $model['debit'] = $totalCost;
            $model['credit'] = '0.00';

            $dimensions[] = [
                'dimension_type_id' => $this->dimensions->type('warehouse')->id,
                'dimension_value_id' => $this->dimensions->warehouseValue($store, $warehouse)->id,
            ];
        } elseif ($type === 'treasury') {
            $treasury = TreasuryAccount::query()
                ->whereKey((int) ($line['treasury_account_id'] ?? 0))
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->first();

            if (! $treasury) {
                throw new DomainException('حساب خزانهٔ افتتاحیه معتبر نیست.');
            }

            $model['account_id'] = $treasury->gl_account_id;
            $model['treasury_account_id'] = $treasury->id;

            $dimensions[] = [
                'dimension_type_id' => $this->dimensions->type('treasury_account')->id,
                'dimension_value_id' => $this->dimensions->treasuryValue($store, $treasury)->id,
            ];
        } else {
            $account = Account::query()
                ->whereKey((int) ($line['account_id'] ?? 0))
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->first();

            if (! $account || ! $account->isSubsidiary()) {
                throw new DomainException('حساب ردیف افتتاحیه معتبر نیست.');
            }

            if (! in_array($account->type, [
                AccountType::Asset,
                AccountType::Liability,
                AccountType::Equity,
            ], true)) {
                throw new DomainException('افتتاحیه فقط روی حساب‌های دارایی، بدهی و سرمایه مجاز است.');
            }

            $inventoryAccountId = $this->settings->defaultAccountId('inventory', $store->id);

            if ((int) $account->id === (int) $inventoryAccountId) {
                throw new DomainException('موجودی انبار باید از نوع inventory ثبت شود، نه ردیف GL.');
            }

            $model['account_id'] = $account->id;

            if ($type === 'party') {
                $partyId = (int) ($line['party_id'] ?? 0);

                if ($partyId <= 0) {
                    throw new DomainException('برای ردیف طرف‌حساب، Party الزامی است.');
                }

                $model['party_id'] = $partyId;
            }
        }

        if (Decimal::isPositive($model['debit']) === Decimal::isPositive($model['credit'])) {
            throw new DomainException('هر ردیف افتتاحیه باید دقیقاً بدهکار یا بستانکار باشد.');
        }

        return [
            'model' => $model,
            'je' => [
                'account_id' => $model['account_id'],
                'party_id' => $model['party_id'],
                'debit' => $model['debit'],
                'credit' => $model['credit'],
                'description' => $description,
                'dimensions' => $dimensions,
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function assertCanOpen(
        Store $store,
        Branch $branch,
        FiscalYear $fiscalYear,
        string $openingDate,
        string $scope,
        array $lines,
    ): void {
        if (! in_array($scope, ['fiscal_year', 'branch_inception', 'warehouse_inception'], true)) {
            throw new DomainException('نوع افتتاحیه معتبر نیست.');
        }

        if ($scope === 'branch_inception') {
            if ($branch->activated_on?->toDateString() !== $openingDate) {
                throw new DomainException('تاریخ افتتاحیه شعبه باید با تاریخ فعال‌سازی شعبه یکسان باشد.');
            }

            $hasActivity = JournalEntry::query()
                ->where('store_id', $store->id)
                ->where('branch_id', $branch->id)
                ->where('status', 'posted')
                ->exists();

            if ($hasActivity) {
                throw new DomainException('برای شعبهٔ دارای گردش، افتتاحیهٔ تأسیس مجاز نیست.');
            }

            return;
        }

        if ($scope === 'warehouse_inception') {
            $warehouseIds = collect($lines)
                ->where('type', 'inventory')
                ->pluck('warehouse_id')
                ->filter()
                ->unique()
                ->values();

            if ($warehouseIds->count() !== 1) {
                throw new DomainException('افتتاحیهٔ انبار باید فقط برای یک انبار باشد.');
            }

            $warehouse = Warehouse::query()->whereKey((int) $warehouseIds->first())->first();

            if (! $warehouse
                || (int) $warehouse->store_id !== (int) $store->id
                || (int) $warehouse->branch_id !== (int) $branch->id) {
                throw new DomainException('انبار افتتاحیه معتبر نیست.');
            }

            if ($warehouse->activated_on?->toDateString() !== $openingDate) {
                throw new DomainException('تاریخ افتتاحیه انبار باید با تاریخ فعال‌سازی انبار یکسان باشد.');
            }

            if ($warehouse->inventoryMovements()->exists()) {
                throw new DomainException('برای انبار دارای گردش، افتتاحیه مجاز نیست.');
            }

            return;
        }

        if ($openingDate !== $fiscalYear->starts_on->toDateString()) {
            throw new DomainException('تاریخ افتتاحیه باید اولین روز سال مالی باشد.');
        }

        $hasPriorYear = FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('starts_on', '<', $fiscalYear->starts_on)
            ->exists();

        if ($hasPriorYear) {
            throw new DomainException('افتتاحیه فقط برای اولین سال مالی مجاز است.');
        }

        $hasPostedActivity = JournalEntry::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'posted')
            ->exists();

        if ($hasPostedActivity) {
            throw new DomainException('پس از ثبت گردش، افتتاحیه مجاز نیست.');
        }

        $hasOpening = JournalEntry::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('entry_kind', JournalEntryKind::Opening)
            ->exists();

        if ($hasOpening) {
            throw new DomainException('برای این شعبه و سال مالی قبلاً افتتاحیه ثبت شده است.');
        }

        if (InventoryOpening::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branch->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->exists()) {
            throw new DomainException('موجودی افتتاحیهٔ انبار قبلاً ثبت شده است.');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function scopeKey(FiscalYear $fiscalYear, string $scope, array $lines): string
    {
        return match ($scope) {
            'branch_inception' => 'branch_inception',
            'warehouse_inception' => 'warehouse:'.(int) collect($lines)
                ->where('type', 'inventory')
                ->pluck('warehouse_id')
                ->filter()
                ->first(),
            default => 'fiscal_year:'.$fiscalYear->id,
        };
    }

    private function periodId(Store $store, FiscalYear $fiscalYear, string $date): int
    {
        $period = $fiscalYear->periods()
            ->where('store_id', $store->id)
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->first();

        if (! $period) {
            throw new DomainException('برای تاریخ افتتاحیه دورهٔ مالی پیدا نشد.');
        }

        return $period->id;
    }

    public function reverse(OpeningBatch $batch, User $actor): OpeningBatch
    {
        return DB::transaction(function () use ($batch, $actor): OpeningBatch {
            $locked = OpeningBatch::query()
                ->whereKey($batch->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'posted') {
                throw new DomainException('فقط افتتاحیهٔ ثبت‌شده قابل ابطال است.');
            }

            if ($locked->reversal_entry_id !== null) {
                return $locked->refresh();
            }

            $entry = $locked->journalEntry()->first();

            if (! $entry) {
                throw new DomainException('سند حسابداری افتتاحیه پیدا نشد.');
            }

            $inventoryMovements = InventoryMovement::query()
                ->where('source_type', $locked->getMorphClass())
                ->where('source_id', $locked->id)
                ->where('direction', InventoryDirection::In)
                ->where('movement_type', InventoryMovementType::Opening)
                ->orderBy('id')
                ->get();
            $usedMovementIds = [];

            foreach ($locked->lines()->where('line_type', 'inventory')->get() as $line) {
                $sourceMovement = $inventoryMovements->first(
                    fn (InventoryMovement $movement): bool => ! in_array($movement->id, $usedMovementIds, true)
                        && (int) $movement->warehouse_id === (int) $line->warehouse_id
                        && (int) $movement->product_id === (int) $line->product_id
                        && Decimal::compare($movement->quantity, (string) $line->quantity, Decimal::QUANTITY_SCALE) === 0
                        && Decimal::compare($movement->unit_cost, (string) $line->unit_cost, Decimal::UNIT_COST_SCALE) === 0,
                );

                if ($sourceMovement === null) {
                    $sourceMovement = $inventoryMovements->first(
                        fn (InventoryMovement $movement): bool => ! in_array($movement->id, $usedMovementIds, true)
                            && (int) $movement->warehouse_id === (int) $line->warehouse_id
                            && (int) $movement->product_id === (int) $line->product_id,
                    );
                }

                if ($sourceMovement === null) {
                    throw new DomainException('حرکت منبع موجودی این افتتاحیه پیدا نشد.');
                }

                $usedMovementIds[] = $sourceMovement->id;
                $laterExists = InventoryMovement::query()
                    ->where('warehouse_id', $sourceMovement->warehouse_id)
                    ->where('product_id', $sourceMovement->product_id)
                    ->where('id', '!=', $sourceMovement->id)
                    ->where(function ($query) use ($sourceMovement): void {
                        $query->whereDate('movement_date', '>', $sourceMovement->movement_date)
                            ->orWhere(function ($query) use ($sourceMovement): void {
                                $query->whereDate('movement_date', $sourceMovement->movement_date)
                                    ->where('id', '>', $sourceMovement->id);
                            });
                    })
                    ->where(function ($query) use ($locked): void {
                        $query->whereNull('source_type')
                            ->orWhere('source_type', '!=', $locked->getMorphClass())
                            ->orWhereNull('source_id')
                            ->orWhere('source_id', '!=', $locked->id);
                    })
                    ->exists();

                if ($laterExists) {
                    throw new DomainException('ابطال افتتاحیه فقط زمانی مجاز است که برای کالاهای آن گردش بعدی ثبت نشده باشد.');
                }

                $this->inventory->issue(
                    warehouseId: (int) $line->warehouse_id,
                    productId: (int) $line->product_id,
                    quantity: (string) $line->quantity,
                    movementDate: $locked->opening_date->toDateString(),
                    idempotencyKey: "opening-batch:{$locked->id}:reverse:item:{$line->id}",
                    movementType: InventoryMovementType::Adjustment,
                    source: $locked,
                    createdBy: $actor->id,
                    description: 'ابطال موجودی افتتاحیهٔ واحد',
                    costSourceMovement: $sourceMovement,
                );
            }

            $reversal = $this->posting->postReversal($entry, $actor, [
                'description' => "ابطال افتتاحیهٔ واحد {$entry->entry_number}",
            ]);

            $locked->forceFill([
                'status' => 'reversed',
                'reversal_entry_id' => $reversal->id,
                'reversed_at' => now(),
                'reversed_by' => $actor->id,
            ])->save();

            if ($locked->opening_scope === 'branch_inception') {
                $branch = Branch::query()->whereKey($locked->branch_id)->first();

                if ($branch !== null && ! $branch->is_active) {
                    $branch->update([
                        'opening_status' => BranchOpeningStatus::Pending,
                    ]);
                }
            }

            $this->audit->record('opening_batch_reversed', $locked, [
                'status' => 'posted',
            ], [
                'status' => 'reversed',
                'reversal_entry_id' => $reversal->id,
            ], 'ابطال افتتاحیهٔ واحد');

            return $locked->refresh()->load('lines');
        }, attempts: 3);
    }

    /**
     * @return array<string, string>
     */
    public function reconciliation(OpeningBatch $batch): array
    {
        $batch->loadMissing('journalEntry', 'lines');
        $gl = $batch->journalEntry?->totalDebit() ?? '0.00';
        $lineTotal = Decimal::normalize((string) $batch->lines()->sum('debit'), 2);
        $inventoryLines = Decimal::normalize((string) $batch->lines()->where('line_type', 'inventory')->sum('debit'), 2);
        $partyLines = Decimal::normalize((string) $batch->lines()->where('line_type', 'party')->sum('debit'), 2);
        $treasuryLines = Decimal::normalize((string) $batch->lines()->where('line_type', 'treasury')->sum('debit'), 2);
        $inventoryMovements = Decimal::normalize((string) DB::table('inventory_movements')
            ->where('source_type', $batch->getMorphClass())
            ->where('source_id', $batch->id)
            ->sum('total_cost'), 2);

        return [
            'gl' => $gl,
            'lines_total' => $lineTotal,
            'inventory_lines' => $inventoryLines,
            'party_lines' => $partyLines,
            'treasury_lines' => $treasuryLines,
            'inventory_movements' => $inventoryMovements,
            'subledger' => $inventoryMovements,
            'difference' => Decimal::subtract($gl, $lineTotal, 2),
            'inventory_difference' => Decimal::subtract($inventoryLines, $inventoryMovements, 2),
        ];
    }
}
