<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->boolean('is_supply_draft')
                ->default(false)
                ->after('source_quotation_id');
            $table->foreignId('supply_for_invoice_id')
                ->nullable()
                ->after('is_supply_draft')
                ->constrained('invoices')
                ->nullOnDelete();

            $table->index(['supply_for_invoice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex(['supply_for_invoice_id', 'status']);
            $table->dropConstrainedForeignId('supply_for_invoice_id');
            $table->dropColumn('is_supply_draft');
        });
    }
};
