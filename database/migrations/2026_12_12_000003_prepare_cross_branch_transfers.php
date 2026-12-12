<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table): void {
            $table->foreignId('destination_branch_id')
                ->nullable()
                ->after('branch_id')
                ->constrained('branches')
                ->restrictOnDelete();
            $table->string('status', 24)
                ->default('posted')
                ->after('transfer_number');
            $table->timestamp('dispatched_at')->nullable()->after('notes');
            $table->foreignId('dispatched_by')
                ->nullable()
                ->after('dispatched_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('received_at')->nullable()->after('dispatched_by');
            $table->foreignId('received_by')
                ->nullable()
                ->after('received_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('source_journal_entry_id')
                ->nullable()
                ->after('received_by')
                ->constrained('journal_entries')
                ->nullOnDelete();
        });

        DB::table('inventory_transfers')->update([
            'destination_branch_id' => DB::raw('branch_id'),
            'status' => 'posted',
            'dispatched_at' => DB::raw('created_at'),
            'received_at' => DB::raw('created_at'),
        ]);

        Schema::table('inventory_transfer_items', function (Blueprint $table): void {
            $table->foreignId('source_movement_id')
                ->nullable()
                ->after('product_id')
                ->constrained('inventory_movements')
                ->nullOnDelete();
            $table->decimal('received_quantity', 18, 3)->default(0)->after('total_cost');
            $table->decimal('received_total_cost', 18, 2)->default(0)->after('received_quantity');
            $table->decimal('discrepancy_quantity', 18, 3)->default(0)->after('received_total_cost');
            $table->decimal('discrepancy_total_cost', 18, 2)->default(0)->after('discrepancy_quantity');
        });

        DB::table('inventory_transfer_items')->update([
            'received_quantity' => DB::raw('quantity'),
            'received_total_cost' => DB::raw('total_cost'),
        ]);

        Schema::create('inventory_transfer_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_transfer_id')
                ->constrained('inventory_transfers')
                ->cascadeOnDelete();
            $table->date('receipt_date');
            $table->decimal('quantity', 18, 3);
            $table->decimal('total_cost', 18, 2);
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();
            $table->string('idempotency_key', 120)->unique();
            $table->string('idempotency_request_hash', 64);
            $table->foreignId('received_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_transfer_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_transfer_receipt_id')
                ->constrained('inventory_transfer_receipts', 'id', 'transfer_receipt_items_receipt_fk')
                ->cascadeOnDelete();
            $table->foreignId('inventory_transfer_item_id')
                ->constrained('inventory_transfer_items', 'id', 'transfer_receipt_items_item_fk')
                ->restrictOnDelete();
            $table->decimal('quantity', 18, 3);
            $table->decimal('unit_cost', 18, 4);
            $table->decimal('total_cost', 18, 2);
            $table->timestamps();

            $table->unique(
                ['inventory_transfer_receipt_id', 'inventory_transfer_item_id'],
                'transfer_receipt_item_unique',
            );
        });

        Schema::create('inventory_transfer_discrepancies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_transfer_id')
                ->constrained('inventory_transfers')
                ->cascadeOnDelete();
            $table->foreignId('inventory_transfer_item_id')
                ->nullable()
                ->constrained('inventory_transfer_items', 'id', 'transfer_discrepancies_item_fk')
                ->nullOnDelete();
            $table->decimal('quantity', 18, 3);
            $table->decimal('total_cost', 18, 2);
            $table->text('reason');
            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();
            $table->timestamps();
        });

        $branchTypeId = DB::table('dimension_types')
            ->whereNull('store_id')
            ->where('code', 'branch')
            ->value('id');

        if ($branchTypeId === null) {
            $branchTypeId = DB::table('dimension_types')->insertGetId([
                'store_id' => null,
                'code' => 'branch',
                'name' => 'شعبه',
                'source_kind' => 'branch',
                'is_system' => true,
                'is_active' => true,
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('branches')
            ->select('id', 'store_id', 'code', 'name')
            ->orderBy('id')
            ->chunkById(200, function ($branches) use ($branchTypeId): void {
                foreach ($branches as $branch) {
                    DB::table('dimension_values')->insertOrIgnore([
                        'dimension_type_id' => $branchTypeId,
                        'store_id' => $branch->store_id,
                        'branch_id' => $branch->id,
                        'branch_scope_id' => $branch->id,
                        'source_kind' => 'branch',
                        'code' => $branch->code,
                        'name' => $branch->name,
                        'is_active' => true,
                        'version' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_transfer_discrepancies');
        Schema::dropIfExists('inventory_transfer_receipt_items');
        Schema::dropIfExists('inventory_transfer_receipts');

        Schema::table('inventory_transfer_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_movement_id');
            $table->dropColumn([
                'received_quantity',
                'received_total_cost',
                'discrepancy_quantity',
                'discrepancy_total_cost',
            ]);
        });

        Schema::table('inventory_transfers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_journal_entry_id');
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('dispatched_by');
            $table->dropConstrainedForeignId('destination_branch_id');
            $table->dropColumn(['status', 'dispatched_at', 'received_at']);
        });
    }
};
