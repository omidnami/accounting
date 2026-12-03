<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units_of_measure', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 50)->unique();
            $table->string('dimension', 20)->default('quantity');
            $table->unsignedTinyInteger('precision')->default(3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'name'], 'units_active_name_index');
        });

        Schema::create('product_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('unit_of_measure_id')
                ->constrained('units_of_measure')
                ->restrictOnDelete();
            $table->boolean('is_base')->default(false);
            $table->boolean('is_purchase')->default(false);
            $table->boolean('is_sales')->default(false);
            $table->decimal('conversion_factor_to_base', 18, 6)->default(1);
            $table->timestamps();

            $table->unique(
                ['product_id', 'unit_of_measure_id'],
                'product_units_product_unit_unique',
            );
            $table->index(['product_id', 'is_base'], 'product_units_product_base_index');
        });

        Schema::create('unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')
                ->nullable()
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('from_unit_id')
                ->constrained('units_of_measure')
                ->restrictOnDelete();
            $table->foreignId('to_unit_id')
                ->constrained('units_of_measure')
                ->restrictOnDelete();
            $table->decimal('factor', 18, 6);
            $table->timestamps();

            $table->unique(
                ['product_id', 'from_unit_id', 'to_unit_id'],
                'unit_conversions_product_pair_unique',
            );
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->foreignId('unit_of_measure_id')
                ->nullable()
                ->after('unit')
                ->constrained('units_of_measure')
                ->nullOnDelete();
            $table->string('unit_name_snapshot', 50)->nullable()->after('unit_of_measure_id');
            $table->decimal('conversion_factor_snapshot', 18, 6)->nullable()->after('unit_name_snapshot');
            $table->decimal('base_quantity', 15, 3)->nullable()->after('quantity');

            $table->index(['unit_of_measure_id'], 'invoice_items_unit_index');
        });

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('unit_of_measure_id')
                ->nullable()
                ->after('product_id')
                ->constrained('units_of_measure')
                ->nullOnDelete();
            $table->string('unit_name_snapshot', 50)->nullable()->after('unit_of_measure_id');
            $table->decimal('conversion_factor_snapshot', 18, 6)->nullable()->after('unit_name_snapshot');
            $table->decimal('base_quantity', 15, 3)->nullable()->after('quantity');

            $table->index(['unit_of_measure_id'], 'inventory_movements_unit_index');
        });

        $this->seedCommonUnits();
        $this->backfillProducts();
        $this->backfillInvoiceItems();
        $this->backfillInventoryMovements();
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('inventory_movements_unit_index');
            $table->dropConstrainedForeignId('unit_of_measure_id');
            $table->dropColumn([
                'unit_name_snapshot',
                'conversion_factor_snapshot',
                'base_quantity',
            ]);
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropIndex('invoice_items_unit_index');
            $table->dropConstrainedForeignId('unit_of_measure_id');
            $table->dropColumn([
                'unit_name_snapshot',
                'conversion_factor_snapshot',
                'base_quantity',
            ]);
        });

        Schema::dropIfExists('unit_conversions');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('units_of_measure');
    }

    private function seedCommonUnits(): void
    {
        $now = now();
        $units = [
            ['code' => 'PCS', 'name' => 'عدد', 'dimension' => 'quantity', 'precision' => 3],
            ['code' => 'PACK', 'name' => 'بسته', 'dimension' => 'quantity', 'precision' => 3],
            ['code' => 'BOX', 'name' => 'جعبه', 'dimension' => 'quantity', 'precision' => 3],
            ['code' => 'KG', 'name' => 'کیلوگرم', 'dimension' => 'weight', 'precision' => 3],
            ['code' => 'G', 'name' => 'گرم', 'dimension' => 'weight', 'precision' => 3],
            ['code' => 'L', 'name' => 'لیتر', 'dimension' => 'volume', 'precision' => 3],
            ['code' => 'ML', 'name' => 'میلی‌لیتر', 'dimension' => 'volume', 'precision' => 3],
            ['code' => 'M', 'name' => 'متر', 'dimension' => 'length', 'precision' => 3],
            ['code' => 'CM', 'name' => 'سانتی‌متر', 'dimension' => 'length', 'precision' => 3],
        ];

        foreach ($units as $unit) {
            DB::table('units_of_measure')->updateOrInsert(
                ['code' => $unit['code']],
                [
                    ...$unit,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    private function backfillProducts(): void
    {
        $now = now();
        $units = DB::table('units_of_measure')->get(['id', 'name'])->keyBy('name');

        DB::table('products')
            ->orderBy('id')
            ->get(['id', 'unit'])
            ->each(function (object $product) use ($units, $now): void {
                $name = trim((string) ($product->unit ?? ''));

                if ($name === '') {
                    $name = 'عدد';
                }

                $unit = $units->get($name);

                if ($unit === null) {
                    $id = DB::table('units_of_measure')->insertGetId([
                        'code' => 'CUSTOM_'.$product->id,
                        'name' => $name,
                        'dimension' => 'custom',
                        'precision' => 3,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $unit = (object) ['id' => $id, 'name' => $name];
                    $units->put($name, $unit);
                }

                DB::table('product_units')->updateOrInsert(
                    [
                        'product_id' => $product->id,
                        'unit_of_measure_id' => $unit->id,
                    ],
                    [
                        'is_base' => true,
                        'is_purchase' => true,
                        'is_sales' => true,
                        'conversion_factor_to_base' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );

                DB::table('products')
                    ->where('id', $product->id)
                    ->update(['unit' => $unit->name]);
            });
    }

    private function backfillInvoiceItems(): void
    {
        $baseUnits = DB::table('product_units')
            ->where('is_base', true)
            ->pluck('unit_of_measure_id', 'product_id');

        DB::table('invoice_items')
            ->whereNull('base_quantity')
            ->orderBy('id')
            ->get(['id', 'product_id', 'unit', 'quantity'])
            ->each(function (object $item) use ($baseUnits): void {
                DB::table('invoice_items')
                    ->where('id', $item->id)
                    ->update([
                        'unit_of_measure_id' => $baseUnits->get($item->product_id),
                        'unit_name_snapshot' => $item->unit,
                        'conversion_factor_snapshot' => 1,
                        'base_quantity' => $item->quantity,
                    ]);
            });
    }

    private function backfillInventoryMovements(): void
    {
        $baseUnits = DB::table('product_units')
            ->where('is_base', true)
            ->pluck('unit_of_measure_id', 'product_id');

        DB::table('inventory_movements')
            ->whereNull('base_quantity')
            ->orderBy('id')
            ->get(['id', 'product_id', 'quantity'])
            ->each(function (object $movement) use ($baseUnits): void {
                $unitId = $baseUnits->get($movement->product_id);
                $unitName = $unitId === null
                    ? null
                    : DB::table('units_of_measure')->where('id', $unitId)->value('name');

                DB::table('inventory_movements')
                    ->where('id', $movement->id)
                    ->update([
                        'unit_of_measure_id' => $unitId,
                        'unit_name_snapshot' => $unitName,
                        'conversion_factor_snapshot' => 1,
                        'base_quantity' => $movement->quantity,
                    ]);
            });
    }
};
