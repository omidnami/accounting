<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $code
 * @property string $name
 * @property string $dimension
 * @property int $precision
 * @property bool $is_active
 */
class UnitOfMeasure extends Model
{
    /** @use HasFactory<static> */
    use HasFactory;

    protected $table = 'units_of_measure';

    protected $fillable = [
        'code',
        'name',
        'dimension',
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

    /** @return HasMany<ProductUnit, $this> */
    public function productUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    /** @return HasMany<UnitConversion, $this> */
    public function outgoingConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'from_unit_id');
    }

    /** @return HasMany<UnitConversion, $this> */
    public function incomingConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'to_unit_id');
    }
}
