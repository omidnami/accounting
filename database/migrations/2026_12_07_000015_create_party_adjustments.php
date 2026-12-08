<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('party_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->string('document_number', 80)->unique();
            $table->date('adjustment_date');
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->string('effect', 30);
            $table->foreignId('gl_account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->text('reason');
            $table->string('status', 20)->default('posted');
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->foreignId('reversal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['store_id', 'branch_id', 'adjustment_date'],
                'party_adjustments_scope_date_index',
            );
            $table->index(['party_id', 'effect'], 'party_adjustments_party_effect_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('party_adjustments');
    }
};
