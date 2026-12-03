<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Support\Decimal;
use DomainException;

class UnitConversionService
{
    /**
     * @return array{
     *     unit_of_measure_id: int|null,
     *     unit_name_snapshot: string,
     *     conversion_factor_snapshot: string,
     *     base_quantity: string,
     *     unit: ProductUnit|null
     * }
     */
    public function resolve(
        Product $product,
        ?int $unitOfMeasureId,
        string $context,
        string|int|float $quantity,
    ): array {
        $quantity = Decimal::normalize($quantity, Decimal::QUANTITY_SCALE);

        if ($unitOfMeasureId === null || $unitOfMeasureId === 0) {
            $base = $this->baseUnit($product);

            if ($base === null) {
                return [
                    'unit_of_measure_id' => null,
                    'unit_name_snapshot' => $product->unit ?: 'عدد',
                    'conversion_factor_snapshot' => '1.000000',
                    'base_quantity' => $quantity,
                    'unit' => null,
                ];
            }

            return [
                'unit_of_measure_id' => $base->unit_of_measure_id,
                'unit_name_snapshot' => $base->unit?->name ?? ($product->unit ?: 'عدد'),
                'conversion_factor_snapshot' => '1.000000',
                'base_quantity' => $quantity,
                'unit' => $base,
            ];
        }

        $unit = ProductUnit::query()
            ->with('unit')
            ->where('product_id', $product->id)
            ->where('unit_of_measure_id', $unitOfMeasureId)
            ->first();

        if ($unit === null) {
            throw new DomainException('واحد انتخاب‌شده برای این کالا تعریف نشده است.');
        }

        if ($unit->unit === null || ! $unit->unit->is_active) {
            throw new DomainException('واحد انتخاب‌شده غیرفعال است.');
        }

        if ($context === 'purchase' && ! $unit->is_base && ! $unit->is_purchase) {
            throw new DomainException('این واحد برای خرید این کالا مجاز نیست.');
        }

        if ($context === 'sales' && ! $unit->is_base && ! $unit->is_sales) {
            throw new DomainException('این واحد برای فروش این کالا مجاز نیست.');
        }

        $factor = Decimal::normalize($unit->conversion_factor_to_base, 6);

        if (! Decimal::isPositive($factor)) {
            throw new DomainException('ضریب تبدیل واحد باید بزرگ‌تر از صفر باشد.');
        }

        $baseQuantity = Decimal::multiply($quantity, $factor, Decimal::QUANTITY_SCALE);

        if (! Decimal::isPositive($baseQuantity)) {
            throw new DomainException('مقدار پایهٔ محاسبه‌شده باید بزرگ‌تر از صفر باشد.');
        }

        return [
            'unit_of_measure_id' => $unit->unit_of_measure_id,
            'unit_name_snapshot' => $unit->unit->name,
            'conversion_factor_snapshot' => $factor,
            'base_quantity' => $baseQuantity,
            'unit' => $unit,
        ];
    }

    public function baseUnit(Product $product): ?ProductUnit
    {
        return ProductUnit::query()
            ->with('unit')
            ->where('product_id', $product->id)
            ->where('is_base', true)
            ->first();
    }

    /**
     * @return array{unit_of_measure_id: int|null, unit_name_snapshot: string|null, conversion_factor_snapshot: string, base_quantity: string}
     */
    public function baseSnapshot(Product $product, string|int|float $quantity): array
    {
        $base = $this->baseUnit($product);
        $quantity = Decimal::normalize($quantity, Decimal::QUANTITY_SCALE);

        return [
            'unit_of_measure_id' => $base?->unit_of_measure_id,
            'unit_name_snapshot' => $base?->unit?->name ?? ($product->unit ?: null),
            'conversion_factor_snapshot' => '1.000000',
            'base_quantity' => $quantity,
        ];
    }

    /**
     * @return array<int, array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     is_base: bool,
     *     conversion_factor_to_base: string
     * }>
     */
    public function options(Product $product, string $context): array
    {
        $flag = $context === 'purchase' ? 'is_purchase' : 'is_sales';

        return ProductUnit::query()
            ->with('unit')
            ->where('product_id', $product->id)
            ->whereHas('unit', fn ($query) => $query->where('is_active', true))
            ->where(fn ($query) => $query->where('is_base', true)->orWhere($flag, true))
            ->orderByDesc('is_base')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductUnit $unit): array => [
                'id' => $unit->unit_of_measure_id,
                'code' => $unit->unit?->code ?? '',
                'name' => $unit->unit?->name ?? '',
                'is_base' => $unit->is_base,
                'conversion_factor_to_base' => Decimal::normalize(
                    $unit->conversion_factor_to_base,
                    6,
                ),
            ])
            ->values()
            ->all();
    }
}
