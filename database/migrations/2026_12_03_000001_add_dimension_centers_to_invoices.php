<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('cost_center_dimension_value_id')
                ->nullable()
                ->constrained('dimension_values')
                ->nullOnDelete();
            $table->foreignId('profit_center_dimension_value_id')
                ->nullable()
                ->constrained('dimension_values')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_center_dimension_value_id');
            $table->dropConstrainedForeignId('profit_center_dimension_value_id');
        });
    }
};
