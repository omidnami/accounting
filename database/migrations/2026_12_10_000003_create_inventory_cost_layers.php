<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_cost_layers')) {
            Schema::create('inventory_cost_layers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
                $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->foreignId('product_batch_id')
                    ->nullable()
                    ->constrained('product_batches')
                    ->nullOnDelete();
                $table->foreignId('source_movement_id')
                    ->nullable()
                    ->constrained('inventory_movements')
                    ->nullOnDelete();
                $table->foreignId('source_layer_id')
                    ->nullable()
                    ->constrained('inventory_cost_layers')
                    ->nullOnDelete();
                $table->date('received_at');
                $table->decimal('quantity_received', 18, 3);
                $table->decimal('quantity_remaining', 18, 3)->default(0);
                $table->decimal('unit_cost', 18, 4);
                $table->decimal('value_received', 18, 2);
                $table->decimal('value_remaining', 18, 2)->default(0);
                $table->string('status', 20)->default('open');
                $table->timestamps();

                $table->index([
                    'warehouse_id',
                    'product_id',
                    'status',
                    'received_at',
                    'id',
                ], 'inventory_cost_layers_fifo_idx');
                $table->index(['product_batch_id', 'status'], 'inventory_cost_layers_batch_idx');
            });
        }

        if (! Schema::hasTable('inventory_movement_cost_allocations')) {
            Schema::create('inventory_movement_cost_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('inventory_movement_id')
                    ->constrained('inventory_movements', 'id', 'cost_alloc_movement_fk')
                    ->cascadeOnDelete();
                $table->foreignId('inventory_cost_layer_id')
                    ->constrained('inventory_cost_layers', 'id', 'cost_alloc_layer_fk')
                    ->restrictOnDelete();
                $table->decimal('quantity', 18, 3);
                $table->decimal('unit_cost', 18, 4);
                $table->decimal('total_cost', 18, 2);
                $table->timestamps();

                $table->unique(
                    ['inventory_movement_id', 'inventory_cost_layer_id'],
                    'movement_cost_layer_unique',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movement_cost_allocations');
        Schema::dropIfExists('inventory_cost_layers');
    }
};
