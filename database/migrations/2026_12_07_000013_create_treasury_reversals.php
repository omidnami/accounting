<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_reversals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 40);
            $table->unsignedBigInteger('document_id');
            $table->foreignId('original_journal_entry_id')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('posted');
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['document_type', 'document_id'],
                'treasury_reversals_document_unique',
            );
            $table->index(
                ['store_id', 'branch_id', 'created_at'],
                'treasury_reversals_scope_created_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_reversals');
    }
};
