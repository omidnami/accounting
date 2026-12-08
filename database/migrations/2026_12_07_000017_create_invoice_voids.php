<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_voids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->unique()->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('posted');
            $table->foreignId('original_journal_entry_id')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();
            $table->string('idempotency_key', 120)->unique();
            $table->string('request_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at');
            $table->timestamps();

            $table->index(
                ['store_id', 'branch_id', 'voided_at'],
                'invoice_voids_scope_voided_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_voids');
    }
};
