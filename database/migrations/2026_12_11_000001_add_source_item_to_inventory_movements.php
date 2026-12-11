<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('inventory_movements', 'source_item_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('source_item_id')
                ->nullable()
                ->after('source_id')
                ->constrained('invoice_items', 'id', 'inventory_movements_source_item_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('inventory_movements', 'source_item_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropForeign('inventory_movements_source_item_fk');
            $table->dropColumn('source_item_id');
        });
    }
};
