<?php

namespace App\Services\Treasury;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransfer;
use App\Models\User;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DimensionService;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\PostingService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class TreasuryTransferService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly DocumentNumberService $documentNumbers,
        private readonly AccountingPeriodLockService $periods,
        private readonly DimensionService $dimensions,
    ) {}

    public function transfer(
        Store $store,
        Branch $branch,
        string $transferDate,
        int $sourceAccountId,
        int $destinationAccountId,
        string|int|float $amount,
        ?string $reference,
        ?string $description,
        User $actor,
        string $idempotencyKey,
    ): TreasuryTransfer {
        if (! $actor->canManageTreasury()) {
            throw new AuthorizationException;
        }

        $transferDate = CarbonImmutable::parse($transferDate)->toDateString();
        $amount = Decimal::normalize($amount, Decimal::MONEY_SCALE);
        $reference = $this->nullableText($reference);
        $description = $this->nullableText($description);
        $payload = [
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'transfer_date' => $transferDate,
            'source_treasury_account_id' => $sourceAccountId,
            'destination_treasury_account_id' => $destinationAccountId,
            'amount' => $amount,
            'reference' => $reference,
            'description' => $description,
        ];
        $hash = IdempotencyHasher::hash('treasury.transfer', $payload);

        try {
            return DB::transaction(function () use (
                $store,
                $branch,
                $transferDate,
                $sourceAccountId,
                $destinationAccountId,
                $amount,
                $reference,
                $description,
                $actor,
                $idempotencyKey,
                $hash,
            ): TreasuryTransfer {
                $existing = TreasuryTransfer::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری با درخواست متفاوت استفاده شده است.');
                    }

                    return $existing->load([
                        'sourceTreasuryAccount',
                        'destinationTreasuryAccount',
                        'journalEntry',
                    ]);
                }

                if (! Decimal::isPositive($amount)) {
                    throw new DomainException('مبلغ انتقال باید بزرگ‌تر از صفر باشد.');
                }

                if ($sourceAccountId === $destinationAccountId) {
                    throw new DomainException('حساب مبدأ و مقصد انتقال نباید یکسان باشند.');
                }

                $accounts = TreasuryAccount::query()
                    ->whereIn('id', [$sourceAccountId, $destinationAccountId])
                    ->where('store_id', $store->id)
                    ->where('branch_id', $branch->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $source = $accounts->get($sourceAccountId);
                $destination = $accounts->get($destinationAccountId);

                if ($source === null || $destination === null) {
                    throw new DomainException('حساب مبدأ یا مقصد انتقال معتبر نیست.');
                }

                if (! $source->is_active || ! $destination->is_active) {
                    throw new DomainException('حساب مبدأ و مقصد انتقال باید فعال باشند.');
                }

                if (! $source->glAccount()->where('is_active', true)->exists()
                    || ! $destination->glAccount()->where('is_active', true)->exists()) {
                    throw new DomainException('حساب دفتر کل مبدأ یا مقصد انتقال فعال نیست.');
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $branch->id,
                    $transferDate,
                );

                $transfer = TreasuryTransfer::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'transfer_number' => $this->documentNumbers->next(
                        $store->id,
                        $branch->id,
                        $context['fiscal_year']->id,
                        DocumentType::TreasuryTransfer,
                    ),
                    'transfer_date' => $transferDate,
                    'source_treasury_account_id' => $source->id,
                    'destination_treasury_account_id' => $destination->id,
                    'amount' => $amount,
                    'reference' => $reference,
                    'description' => $description,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'status' => 'posted',
                    'created_by' => $actor->id,
                ]);

                $treasuryType = $this->dimensions->type('treasury_account');
                $sourceValue = $this->dimensions->treasuryValue($store, $source);
                $destinationValue = $this->dimensions->treasuryValue($store, $destination);

                $entry = $this->posting->post([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'entry_date' => $transferDate,
                    'description' => "انتقال وجه {$transfer->transfer_number}",
                    'source_type' => $transfer->getMorphClass(),
                    'source_id' => $transfer->id,
                    'created_by' => $actor->id,
                ], [
                    [
                        'account_id' => $destination->gl_account_id,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'description' => 'افزایش موجودی حساب مقصد انتقال',
                        'cashflow_category' => 'internal_transfer',
                        'dimensions' => [[
                            'dimension_type_id' => $treasuryType->id,
                            'dimension_value_id' => $destinationValue->id,
                        ]],
                    ],
                    [
                        'account_id' => $source->gl_account_id,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'description' => 'کاهش موجودی حساب مبدأ انتقال',
                        'cashflow_category' => 'internal_transfer',
                        'dimensions' => [[
                            'dimension_type_id' => $treasuryType->id,
                            'dimension_value_id' => $sourceValue->id,
                        ]],
                    ],
                ], $actor);

                $transfer->forceFill(['journal_entry_id' => $entry->id])->save();

                return $transfer->refresh()->load([
                    'sourceTreasuryAccount',
                    'destinationTreasuryAccount',
                    'journalEntry',
                ]);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = TreasuryTransfer::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null && hash_equals($existing->request_hash, $hash)) {
                return $existing->load([
                    'sourceTreasuryAccount',
                    'destinationTreasuryAccount',
                    'journalEntry',
                ]);
            }

            throw $exception;
        }
    }

    private function nullableText(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
