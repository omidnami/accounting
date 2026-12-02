<?php

namespace App\Services\Accounting;

use App\Models\Currency;
use App\Models\CurrencyRate;
use App\Models\Store;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DomainException;

class CurrencyService
{
    public const RATE_SCALE = 8;

    public const ORIGINAL_SCALE = 4;

    public const BASE_SCALE = 2;

    public function baseCurrency(Store $store): Currency
    {
        if ($store->base_currency_id !== null) {
            return Currency::query()->findOrFail($store->base_currency_id);
        }

        $currency = $this->findOrCreate((string) ($store->currency ?: 'IRR'));

        if ($store->exists && $store->base_currency_id === null) {
            $store->forceFill(['base_currency_id' => $currency->id])->save();
        }

        return $currency;
    }

    public function findOrCreate(string $code): Currency
    {
        $code = strtoupper(trim($code));

        if ($code === '') {
            throw new DomainException('کد ارز نمی‌تواند خالی باشد.');
        }

        return Currency::query()->firstOrCreate(
            ['code' => $code],
            [
                'name' => $code,
                'precision' => 2,
                'is_active' => true,
            ],
        );
    }

    /**
     * نرخ ارز خارجی به ارز پایه: چند واحد پایه برای یک واحد ارز خارجی.
     */
    public function rateToBase(
        Currency $quote,
        Store $store,
        CarbonImmutable $at,
    ): string {
        $base = $this->baseCurrency($store);

        if ($base->is($quote)) {
            return '1.00000000';
        }

        $rate = CurrencyRate::query()
            ->where('base_currency_id', $base->id)
            ->where('quote_currency_id', $quote->id)
            ->where('effective_at', '<=', $at)
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();

        if (! $rate) {
            throw new DomainException(
                "نرخ تسعیر برای ارز {$quote->code} در تاریخ {$at->toDateString()} ثبت نشده است.",
            );
        }

        return Decimal::normalize($rate->rate, self::RATE_SCALE);
    }

    public function latestRateToBase(
        Currency $quote,
        Store $store,
        CarbonImmutable $at,
    ): ?string {
        $base = $this->baseCurrency($store);

        if ($base->is($quote)) {
            return '1.00000000';
        }

        $rate = CurrencyRate::query()
            ->where('base_currency_id', $base->id)
            ->where('quote_currency_id', $quote->id)
            ->where('effective_at', '<=', $at)
            ->orderByDesc('effective_at')
            ->orderByDesc('id')
            ->first();

        return $rate ? Decimal::normalize($rate->rate, self::RATE_SCALE) : null;
    }

    public function convert(
        string|int|float $amount,
        Currency $from,
        Currency $to,
        Store $store,
        CarbonImmutable $at,
        ?int $scale = null,
    ): string {
        $scale ??= max(2, (int) $to->precision);

        if ($from->is($to)) {
            return Decimal::normalize($amount, $scale);
        }

        $base = $this->baseCurrency($store);

        $baseAmount = $from->is($base)
            ? (string) $amount
            : Decimal::multiply($amount, $this->rateToBase($from, $store, $at), self::BASE_SCALE + 4);

        if ($to->is($base)) {
            return Decimal::normalize($baseAmount, $scale);
        }

        return Decimal::divide($baseAmount, $this->rateToBase($to, $store, $at), $scale);
    }

    /**
     * @return array{currency_id: int, exchange_rate_snapshot: string, original_amount: string, base_amount: string}
     */
    public function snapshot(
        string|int|float $originalAmount,
        Currency $currency,
        Store $store,
        CarbonImmutable $at,
    ): array {
        $base = $this->baseCurrency($store);
        $rate = $currency->is($base)
            ? '1.00000000'
            : $this->rateToBase($currency, $store, $at);

        $baseAmount = $currency->is($base)
            ? Decimal::normalize($originalAmount, self::BASE_SCALE)
            : Decimal::multiply($originalAmount, $rate, self::BASE_SCALE);

        return [
            'currency_id' => $currency->id,
            'exchange_rate_snapshot' => $rate,
            'original_amount' => Decimal::normalize($originalAmount, self::ORIGINAL_SCALE),
            'base_amount' => $baseAmount,
        ];
    }
}
