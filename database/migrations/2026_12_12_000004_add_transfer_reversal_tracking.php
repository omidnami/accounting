<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table): void {
            $table->timestamp('reversal_requested_at')->nullable()->after('received_by');
            $table->foreignId('reversal_requested_by')
                ->nullable()
                ->after('reversal_requested_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('reversal_reason')->nullable()->after('reversal_requested_by');
            $table->timestamp('reversal_source_approved_at')->nullable()->after('reversal_reason');
            $table->foreignId('reversal_source_approved_by')
                ->nullable()
                ->after('reversal_source_approved_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reversal_destination_approved_at')->nullable()->after('reversal_source_approved_by');
            $table->foreignId('reversal_destination_approved_by')
                ->nullable()
                ->after('reversal_destination_approved_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reversed_at')->nullable()->after('reversal_destination_approved_by');
            $table->foreignId('reversal_journal_entry_id')
                ->nullable()
                ->after('reversed_at')
                ->constrained('journal_entries')
                ->nullOnDelete();

            $table->index(
                ['store_id', 'status', 'transfer_date'],
                'inventory_transfers_report_status_idx',
            );
            $table->index(
                ['destination_branch_id', 'status'],
                'inventory_transfers_destination_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table): void {
            $table->dropIndex('inventory_transfers_report_status_idx');
            $table->dropIndex('inventory_transfers_destination_status_idx');
            $table->dropConstrainedForeignId('reversal_journal_entry_id');
            $table->dropConstrainedForeignId('reversal_destination_approved_by');
            $table->dropConstrainedForeignId('reversal_source_approved_by');
            $table->dropConstrainedForeignId('reversal_requested_by');
            $table->dropColumn([
                'reversal_requested_at',
                'reversal_reason',
                'reversal_source_approved_at',
                'reversal_destination_approved_at',
                'reversed_at',
            ]);
        });
    }
};
