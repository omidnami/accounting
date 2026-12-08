<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->foreignId('warehouse_id')
                ->nullable()
                ->after('branch_id')
                ->constrained('warehouses')
                ->nullOnDelete();
            $table->foreignId('source_quotation_id')
                ->nullable()
                ->after('parent_invoice_id')
                ->constrained('invoices')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_quotation_id');
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
