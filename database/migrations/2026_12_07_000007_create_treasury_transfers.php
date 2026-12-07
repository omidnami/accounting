<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->string('transfer_number', 80)->unique();
            $table->date('transfer_date');
            $table->foreignId('source_treasury_account_id')
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->foreignId('destination_treasury_account_id')
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('reference')->nullable();
            $table->text('description')->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->string('status', 20)->default('posted');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['store_id', 'branch_id', 'transfer_date'],
                'treasury_transfers_scope_date_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_transfers');
    }
};
