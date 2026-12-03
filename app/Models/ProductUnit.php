<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $product_id
 * @property int $unit_of_measure_id
 * @property bool $is_base
 * @property bool $is_purchase
 * @property bool $is_sales
 * @property string $conversion_factor_to_base
 */
class ProductUnit extends Model
{
    /** @use HasFactory<static> */
    use HasFactory;

    protected $fillable = [
        'product_id',
        'unit_of_measure_id',
        'is_base',
        'is_purchase',
        'is_sales',
        'conversion_factor_to_base',
    ];

    protected function casts(): array
    {
        return [
            'is_base' => 'boolean',
            'is_purchase' => 'boolean',
            'is_sales' => 'boolean',
            'conversion_factor_to_base' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }
}
