<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_netting_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->date('netting_date');
            $table->decimal('amount', 18, 2);
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('posted');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'branch_id', 'netting_date'], 'netting_batches_scope_date_index');
        });

        Schema::create('treasury_netting_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')
                ->constrained('treasury_netting_batches')
                ->cascadeOnDelete();
            $table->string('side', 20);
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->timestamps();

            $table->unique(['batch_id', 'side', 'invoice_id'], 'netting_lines_batch_side_invoice_unique');
            $table->index(['invoice_id', 'side'], 'netting_lines_invoice_side_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_netting_lines');
        Schema::dropIfExists('treasury_netting_batches');
    }
};
