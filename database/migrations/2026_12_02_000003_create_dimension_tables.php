<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dimension_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')
                ->nullable()
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 120);
            $table->string('source_kind', 30)->default('custom');
            $table->string('module_code', 80)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['store_id', 'code']);
            $table->index(['source_kind', 'is_active']);
        });

        Schema::create('dimension_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dimension_type_id')
                ->constrained('dimension_types')
                ->cascadeOnDelete();
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->foreignId('branch_id')
                ->nullable()
                ->constrained('branches')
                ->nullOnDelete();
            $table->unsignedBigInteger('branch_scope_id')->default(0);
            $table->string('source_kind', 30)->default('custom');
            $table->string('code', 80);
            $table->string('name', 150);
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('dimension_values', 'id', 'dimension_values_parent_fk')
                ->nullOnDelete();
            $table->foreignId('party_id')
                ->nullable()
                ->constrained('parties')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->nullable()
                ->constrained('warehouses')
                ->restrictOnDelete();
            $table->foreignId('treasury_account_id')
                ->nullable()
                ->constrained('treasury_accounts')
                ->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['dimension_type_id', 'store_id', 'branch_scope_id', 'code'], 'dimension_values_scope_code_unique');
            $table->unique(['dimension_type_id', 'party_id'], 'dimension_values_type_party_unique');
            $table->unique(['dimension_type_id', 'warehouse_id'], 'dimension_values_type_warehouse_unique');
            $table->unique(['dimension_type_id', 'treasury_account_id'], 'dimension_values_type_treasury_unique');
            $table->index(['store_id', 'branch_id', 'is_active']);
        });

        Schema::create('account_dimension_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')
                ->constrained('accounts')
                ->cascadeOnDelete();
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->foreignId('dimension_type_id')
                ->constrained('dimension_types')
                ->restrictOnDelete();
            $table->boolean('required')->default(false);
            $table->foreignId('default_dimension_value_id')
                ->nullable()
                ->constrained('dimension_values', 'id', 'adr_default_value_fk')
                ->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'dimension_type_id', 'version'], 'account_dimension_req_account_type_version_unique');
            $table->index(['store_id', 'dimension_type_id', 'required'], 'account_dimension_req_store_type_index');
        });

        Schema::create('journal_entry_line_dimensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_line_id')
                ->constrained('journal_entry_lines', 'id', 'jeld_line_fk')
                ->cascadeOnDelete();
            $table->foreignId('dimension_type_id')
                ->constrained('dimension_types')
                ->restrictOnDelete();
            $table->foreignId('dimension_value_id')
                ->constrained('dimension_values')
                ->restrictOnDelete();
            $table->string('dimension_type_code_snapshot', 50);
            $table->string('value_code_snapshot', 80);
            $table->string('value_name_snapshot', 150);
            $table->unsignedInteger('value_version_snapshot')->default(1);
            $table->string('snapshot_source', 30)->default('live');
            $table->timestamps();

            $table->unique(['journal_entry_line_id', 'dimension_type_id'], 'journal_line_dimension_line_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entry_line_dimensions');
        Schema::dropIfExists('account_dimension_requirements');
        Schema::dropIfExists('dimension_values');
        Schema::dropIfExists('dimension_types');
    }
};
