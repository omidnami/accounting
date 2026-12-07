<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_allocation_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 20);
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->date('allocation_date');
            $table->decimal('amount', 18, 2);
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('posted');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'branch_id', 'allocation_date'], 'allocation_batches_scope_date_index');
        });

        Schema::create('treasury_allocation_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')
                ->constrained('treasury_allocation_batches')
                ->cascadeOnDelete();
            $table->string('source_type', 20);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->timestamps();

            $table->index(['source_type', 'source_id'], 'allocation_lines_source_index');
            $table->index(['invoice_id'], 'allocation_lines_invoice_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_allocation_lines');
        Schema::dropIfExists('treasury_allocation_batches');
    }
};
