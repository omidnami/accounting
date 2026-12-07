<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capital_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->string('document_number', 80)->unique();
            $table->date('transaction_date');
            $table->string('kind', 20);
            $table->string('settlement_type', 20);
            $table->foreignId('treasury_account_id')
                ->nullable()
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->foreignId('asset_account_id')
                ->nullable()
                ->constrained('accounts')
                ->restrictOnDelete();
            $table->foreignId('party_id')
                ->nullable()
                ->constrained('parties')
                ->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('reference')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('posted');
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['store_id', 'branch_id', 'transaction_date'],
                'capital_transactions_scope_date_index',
            );
            $table->index(['store_id', 'kind', 'transaction_date'], 'capital_transactions_kind_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capital_transactions');
    }
};
