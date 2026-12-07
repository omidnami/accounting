<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_vouchers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->string('document_number', 80)->unique();
            $table->date('voucher_date');
            $table->string('kind', 20);
            $table->string('settlement_type', 20);
            $table->foreignId('treasury_account_id')
                ->nullable()
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->foreignId('party_id')
                ->nullable()
                ->constrained('parties')
                ->restrictOnDelete();
            $table->string('reference')->nullable();
            $table->text('description')->nullable();
            $table->decimal('subtotal', 18, 2);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2);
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
                ['store_id', 'branch_id', 'voucher_date'],
                'treasury_vouchers_scope_date_index',
            );
            $table->index(['store_id', 'kind', 'voucher_date'], 'treasury_vouchers_kind_date_index');
        });

        Schema::create('treasury_voucher_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')
                ->constrained('treasury_vouchers')
                ->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 500)->nullable();
            $table->decimal('amount', 18, 2);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('line_total', 18, 2);
            $table->foreignId('cost_center_dimension_value_id')
                ->nullable()
                ->constrained('dimension_values')
                ->nullOnDelete();
            $table->foreignId('profit_center_dimension_value_id')
                ->nullable()
                ->constrained('dimension_values')
                ->nullOnDelete();
            $table->string('cost_center_code_snapshot', 80)->nullable();
            $table->string('cost_center_name_snapshot', 255)->nullable();
            $table->string('profit_center_code_snapshot', 80)->nullable();
            $table->string('profit_center_name_snapshot', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(1);
            $table->timestamps();

            $table->index(['voucher_id', 'sort_order'], 'treasury_voucher_lines_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_voucher_lines');
        Schema::dropIfExists('treasury_vouchers');
    }
};
