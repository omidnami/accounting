<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = [
        'code',
        'name',
        'symbol',
        'precision',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'precision' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CurrencyRate, $this>
     */
    public function baseRates(): HasMany
    {
        return $this->hasMany(CurrencyRate::class, 'base_currency_id');
    }

    /**
     * @return HasMany<CurrencyRate, $this>
     */
    public function quoteRates(): HasMany
    {
        return $this->hasMany(CurrencyRate::class, 'quote_currency_id');
    }
}
