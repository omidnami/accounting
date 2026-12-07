<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('treasury_account_id')
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->string('file_name');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('opening_balance', 18, 2)->nullable();
            $table->decimal('closing_balance', 18, 2)->nullable();
            $table->decimal('total_debit', 18, 2)->default(0);
            $table->decimal('total_credit', 18, 2)->default(0);
            $table->string('status', 20)->default('imported');
            $table->string('file_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['treasury_account_id', 'file_hash'],
                'bank_statement_imports_account_hash_unique',
            );
            $table->index(
                ['store_id', 'branch_id', 'period_end'],
                'bank_statement_imports_scope_period_index',
            );
        });

        Schema::create('bank_statement_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_id')
                ->constrained('bank_statement_imports')
                ->cascadeOnDelete();
            $table->unsignedInteger('line_number');
            $table->date('transaction_date');
            $table->string('description', 500);
            $table->string('reference')->nullable();
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
            $table->string('status', 20)->default('unmatched');
            $table->string('match_type', 20)->nullable();
            $table->foreignId('matched_journal_entry_line_id')
                ->nullable()
                ->constrained('journal_entry_lines')
                ->nullOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['import_id', 'line_number'],
                'bank_statement_lines_import_line_unique',
            );
            $table->unique(
                'matched_journal_entry_line_id',
                'bank_statement_lines_matched_line_unique',
            );
            $table->index(
                ['import_id', 'status'],
                'bank_statement_lines_import_status_index',
            );
            $table->index(
                ['transaction_date', 'status'],
                'bank_statement_lines_date_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statement_imports');
    }
};
