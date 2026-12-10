<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('inventory_movements', 'cost_source_movement_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('cost_source_movement_id')
                ->nullable()
                ->after('movement_type')
                ->constrained('inventory_movements', 'id', 'inventory_movements_cost_source_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('inventory_movements', 'cost_source_movement_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropForeign('inventory_movements_cost_source_fk');
            $table->dropColumn('cost_source_movement_id');
        });
    }
};
