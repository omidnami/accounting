<?php

namespace App\Services\Accounting;

use App\Models\Check;
use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Store;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DomainException;

class CurrencySettingsService
{
    public function __construct(
        private readonly CurrencyService $currencies,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $base = $this->currencies->baseCurrency($store);

        return [
            'base_currency' => [
                'id' => $base->id,
                'code' => $base->code,
                'name' => $base->name,
            ],
            'can_change_base' => $this->canChangeBaseCurrency($store),
            'currencies' => Currency::query()
                ->orderBy('code')
                ->get()
                ->map(fn (Currency $currency): array => [
                    'id' => $currency->id,
                    'code' => $currency->code,
                    'name' => $currency->name,
                    'symbol' => $currency->symbol,
                    'precision' => $currency->precision,
                    'is_active' => $currency->is_active,
                    'is_base' => $currency->is($base),
                ])
                ->values()
                ->all(),
            'rates' => CurrencyRate::query()
                ->with('quoteCurrency')
                ->where('base_currency_id', $base->id)
                ->orderByDesc('effective_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (CurrencyRate $rate): array => [
                    'id' => $rate->id,
                    'quote_currency_id' => $rate->quote_currency_id,
                    'quote_code' => $rate->quoteCurrency?->code,
                    'quote_name' => $rate->quoteCurrency?->name,
                    'rate' => Decimal::normalize($rate->rate, CurrencyService::RATE_SCALE),
                    'effective_at' => $rate->effective_at->toDateString(),
                    'source' => $rate->source,
                ])
                ->values()
                ->all(),
        ];
    }

    public function canChangeBaseCurrency(Store $store): bool
    {
        $hasDocuments = JournalEntry::query()->where('store_id', $store->id)->exists()
            || Invoice::query()->where('store_id', $store->id)->exists()
            || Receipt::query()->where('store_id', $store->id)->exists()
            || Payment::query()->where('store_id', $store->id)->exists()
            || Check::query()->where('store_id', $store->id)->exists();

        if ($hasDocuments) {
            return false;
        }

        return ! CurrencyRate::query()
            ->where('base_currency_id', $store->base_currency_id)
            ->exists();
    }

    /**
     * @param  array{code: string, name: string, symbol?: string|null, precision?: int|string|null}  $data
     */
    public function createCurrency(array $data): Currency
    {
        $code = strtoupper(trim($data['code']));

        if (Currency::query()->where('code', $code)->exists()) {
            throw new DomainException('این کد ارز قبلاً ثبت شده است.');
        }

        return Currency::query()->create([
            'code' => $code,
            'name' => trim($data['name']),
            'symbol' => isset($data['symbol']) && trim((string) $data['symbol']) !== ''
                ? trim((string) $data['symbol'])
                : null,
            'precision' => (int) ($data['precision'] ?? 2),
            'is_active' => true,
        ]);
    }

    public function changeBaseCurrency(Store $store, Currency $currency): void
    {
        if (! $currency->is_active) {
            throw new DomainException('ارز پایه باید فعال باشد.');
        }

        if ($currency->is($this->currencies->baseCurrency($store))) {
            return;
        }

        if (! $this->canChangeBaseCurrency($store)) {
            throw new DomainException('پس از ثبت سند یا نرخ، تغییر ارز پایه مجاز نیست.');
        }

        $store->forceFill([
            'base_currency_id' => $currency->id,
            'currency' => $currency->code,
        ])->save();
    }

    public function addRate(
        Store $store,
        Currency $quote,
        string|int|float $rate,
        string $effectiveAt,
        ?string $source = null,
    ): CurrencyRate {
        $base = $this->currencies->baseCurrency($store);

        if ($quote->is($base)) {
            throw new DomainException('نرخ برای ارز پایه معنا ندارد.');
        }

        if (! $quote->is_active) {
            throw new DomainException('ارز انتخاب‌شده فعال نیست.');
        }

        $normalized = Decimal::normalize($rate, CurrencyService::RATE_SCALE);

        if (! Decimal::isPositive($normalized)) {
            throw new DomainException('نرخ تسعیر باید بزرگ‌تر از صفر باشد.');
        }

        $at = CarbonImmutable::parse($effectiveAt)->startOfDay();

        $source = $source !== null && trim($source) !== '' ? trim($source) : null;

        $existing = CurrencyRate::query()
            ->where('base_currency_id', $base->id)
            ->where('quote_currency_id', $quote->id)
            ->where('effective_at', $at)
            ->first();

        if ($existing) {
            if (Decimal::compare($existing->rate, $normalized, CurrencyService::RATE_SCALE) === 0
                && $existing->source === $source) {
                return $existing;
            }

            $old = [
                'rate' => Decimal::normalize($existing->rate, CurrencyService::RATE_SCALE),
                'source' => $existing->source,
            ];

            $existing->forceFill([
                'rate' => $normalized,
                'source' => $source,
            ])->save();

            $this->audit->record('updated', $existing, $old, [
                'rate' => $normalized,
                'source' => $source,
            ], "ویرایش نرخ تسعیر {$quote->code} در {$at->toDateString()}");

            return $existing;
        }

        $rate = CurrencyRate::query()->create([
            'base_currency_id' => $base->id,
            'quote_currency_id' => $quote->id,
            'effective_at' => $at,
            'rate' => $normalized,
            'source' => $source,
        ]);

        $this->audit->record('created', $rate, [], [
            'rate' => $normalized,
            'source' => $source,
        ], "ثبت نرخ تسعیر {$quote->code} در {$at->toDateString()}");

        return $rate;
    }
}
