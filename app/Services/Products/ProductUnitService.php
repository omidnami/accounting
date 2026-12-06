<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\UnitOfMeasure;
use App\Support\Decimal;
use DomainException;
use Illuminate\Support\Collection;

class ProductUnitService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function sync(Product $product, array $data): void
    {
        $baseUnit = $this->resolveBaseUnit($product, $data);
        $this->assertBaseUnitChangeAllowed($product, $baseUnit);

        $purchaseUnit = $this->resolveSelectedUnit(
            $data['purchase_unit_id'] ?? null,
            $baseUnit,
        );
        $salesUnit = $this->resolveSelectedUnit(
            $data['sales_unit_id'] ?? null,
            $baseUnit,
        );

        $purchaseFactor = $purchaseUnit->is($baseUnit)
            ? '1.000000'
            : $this->factor($data['purchase_conversion_factor'] ?? null);
        $salesFactor = $salesUnit->is($baseUnit)
            ? '1.000000'
            : $this->factor($data['sales_conversion_factor'] ?? null);

        if ($purchaseUnit->is($salesUnit) && $purchaseFactor !== $salesFactor) {
            throw new DomainException('یک واحد خرید و فروش نمی‌تواند دو ضریب تبدیل متفاوت داشته باشد.');
        }

        /** @var array<int, array{unit: UnitOfMeasure, factor: string, purchase: bool, sales: bool}> $rows */
        $rows = [
            $baseUnit->id => [
                'unit' => $baseUnit,
                'factor' => '1.000000',
                'purchase' => $purchaseUnit->is($baseUnit),
                'sales' => $salesUnit->is($baseUnit),
            ],
        ];

        foreach ([
            ['unit' => $purchaseUnit, 'factor' => $purchaseFactor, 'purchase' => true, 'sales' => $salesUnit->is($purchaseUnit)],
            ['unit' => $salesUnit, 'factor' => $salesFactor, 'purchase' => $purchaseUnit->is($salesUnit), 'sales' => true],
        ] as $row) {
            $unit = $row['unit'];

            if ($unit->is($baseUnit)) {
                continue;
            }

            $rows[$unit->id] = [
                'unit' => $unit,
                'factor' => $row['factor'],
                'purchase' => $row['purchase'] || ($rows[$unit->id]['purchase'] ?? false),
                'sales' => $row['sales'] || ($rows[$unit->id]['sales'] ?? false),
            ];
        }

        $product->units()
            ->whereNotIn('unit_of_measure_id', array_keys($rows))
            ->delete();

        foreach ($rows as $unitId => $row) {
            ProductUnit::query()->updateOrCreate(
                [
                    'product_id' => $product->id,
                    'unit_of_measure_id' => $unitId,
                ],
                [
                    'is_base' => $unitId === $baseUnit->id,
                    'is_purchase' => $row['purchase'],
                    'is_sales' => $row['sales'],
                    'conversion_factor_to_base' => $row['factor'],
                ],
            );
        }

        $product->forceFill(['unit' => $baseUnit->name])->save();
    }

    /**
     * @return array{
     *     base_unit_id: int|null,
     *     base_unit_name: string,
     *     purchase_unit_id: int|null,
     *     purchase_conversion_factor: string,
     *     sales_unit_id: int|null,
     *     sales_conversion_factor: string
     * }
     */
    public function configuration(Product $product): array
    {
        $base = $product->baseUnit()->with('unit')->first();
        $purchase = $product->units()
            ->with('unit')
            ->where(fn ($query) => $query->where('is_purchase', true)->orWhere('is_base', true))
            ->orderByDesc('is_base')
            ->first();
        $sales = $product->units()
            ->with('unit')
            ->where(fn ($query) => $query->where('is_sales', true)->orWhere('is_base', true))
            ->orderByDesc('is_base')
            ->first();

        return [
            'base_unit_id' => $base === null ? null : $base->unit_of_measure_id,
            'base_unit_name' => $base === null ? $product->unit : $base->unit->name,
            'purchase_unit_id' => $purchase === null
                ? ($base === null ? null : $base->unit_of_measure_id)
                : $purchase->unit_of_measure_id,
            'purchase_conversion_factor' => $purchase === null
                ? '1.000000'
                : Decimal::normalize($purchase->conversion_factor_to_base, 6),
            'sales_unit_id' => $sales === null
                ? ($base === null ? null : $base->unit_of_measure_id)
                : $sales->unit_of_measure_id,
            'sales_conversion_factor' => $sales === null
                ? '1.000000'
                : Decimal::normalize($sales->conversion_factor_to_base, 6),
        ];
    }

    /** @return Collection<int, UnitOfMeasure> */
    public function activeUnits(): Collection
    {
        return UnitOfMeasure::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'dimension', 'precision']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveBaseUnit(Product $product, array $data): UnitOfMeasure
    {
        $baseUnitId = $data['base_unit_id'] ?? null;

        if ($baseUnitId !== null && $baseUnitId !== '') {
            return UnitOfMeasure::query()
                ->whereKey((int) $baseUnitId)
                ->where('is_active', true)
                ->first()
                ?? throw new DomainException('واحد پایه انتخاب‌شده معتبر یا فعال نیست.');
        }

        $legacyName = trim((string) ($data['unit'] ?? ''));

        if ($legacyName !== '') {
            return $this->findOrCreateUnit($legacyName);
        }

        $existing = $product->baseUnit()->with('unit')->first();

        if ($existing?->unit !== null) {
            return $existing->unit;
        }

        throw new DomainException('واحد پایه کالا الزامی است.');
    }

    private function resolveSelectedUnit(mixed $unitId, UnitOfMeasure $base): UnitOfMeasure
    {
        if ($unitId === null || $unitId === '') {
            return $base;
        }

        return UnitOfMeasure::query()
            ->whereKey((int) $unitId)
            ->where('is_active', true)
            ->first()
            ?? throw new DomainException('واحد انتخاب‌شده معتبر یا فعال نیست.');
    }

    private function factor(mixed $value): string
    {
        if ($value === null || $value === '') {
            throw new DomainException('ضریب تبدیل واحد انتخاب‌شده الزامی است.');
        }

        $factor = Decimal::normalize($value, 6);

        if (! Decimal::isPositive($factor)) {
            throw new DomainException('ضریب تبدیل واحد باید بزرگ‌تر از صفر باشد.');
        }

        return $factor;
    }

    private function assertBaseUnitChangeAllowed(Product $product, UnitOfMeasure $base): void
    {
        $existing = $product->baseUnit()->first();

        if ($existing === null || $existing->unit_of_measure_id === $base->id) {
            return;
        }

        if ($product->invoiceItems()->exists() || $product->inventoryMovements()->exists()) {
            throw new DomainException('واحد پایه کالای دارای گردش قابل تغییر نیست.');
        }
    }

    private function findOrCreateUnit(string $name): UnitOfMeasure
    {
        $unit = UnitOfMeasure::query()->where('name', $name)->first();

        if ($unit !== null) {
            if (! $unit->is_active) {
                throw new DomainException('واحد انتخاب‌شده غیرفعال است.');
            }

            return $unit;
        }

        return UnitOfMeasure::query()->create([
            'code' => $this->customCode($name),
            'name' => $name,
            'dimension' => 'custom',
            'precision' => 3,
            'is_active' => true,
        ]);
    }

    private function customCode(string $name): string
    {
        return 'CUSTOM_'.strtoupper(substr(sha1($name), 0, 8));
    }
}
