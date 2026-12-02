<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entry_line_dimensions', function (Blueprint $table) {
            $table->index(
                ['dimension_type_id', 'dimension_value_id'],
                'journal_line_dimensions_type_value_index',
            );
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['store_id', 'branch_id', 'cost_center_dimension_value_id'], 'invoices_cost_center_index');
            $table->index(['store_id', 'branch_id', 'profit_center_dimension_value_id'], 'invoices_profit_center_index');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_cost_center_index');
            $table->dropIndex('invoices_profit_center_index');
        });

        Schema::table('journal_entry_line_dimensions', function (Blueprint $table) {
            $table->dropIndex('journal_line_dimensions_type_value_index');
        });
    }
};
