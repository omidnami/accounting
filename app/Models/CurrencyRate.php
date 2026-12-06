<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $base_currency_id
 * @property int $quote_currency_id
 * @property string $rate
 * @property CarbonImmutable $effective_at
 * @property string|null $source
 */
class CurrencyRate extends Model
{
    protected $fillable = [
        'base_currency_id',
        'quote_currency_id',
        'rate',
        'effective_at',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'effective_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function baseCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'base_currency_id');
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function quoteCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'quote_currency_id');
    }

    public function isEffectiveAt(CarbonImmutable $at): bool
    {
        return $this->effective_at->lessThanOrEqualTo($at);
    }
}
