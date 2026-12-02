<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_packs', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50);
            $table->string('version', 20);
            $table->string('name', 150);
            $table->boolean('is_system')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('manifest_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['code', 'version']);
        });

        Schema::create('account_pack_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_pack_id')
                ->constrained('account_packs')
                ->cascadeOnDelete();
            $table->string('item_key', 80);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('type', 20);
            $table->string('level', 20);
            $table->string('parent_code', 20)->nullable();
            $table->string('normal_balance', 10);
            $table->boolean('requires_party')->default(false);
            $table->boolean('is_contra')->default(false);
            $table->string('posting_policy', 20)->default('postable');
            $table->boolean('is_optional')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['account_pack_id', 'item_key']);
            $table->unique(['account_pack_id', 'code']);
        });

        Schema::create('store_account_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->foreignId('account_pack_id')
                ->constrained('account_packs')
                ->restrictOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['store_id', 'account_pack_id']);
        });

        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->foreignId('account_pack_id')
                ->constrained('account_packs')
                ->restrictOnDelete();
            $table->string('mapping_key', 80);
            $table->foreignId('account_id')
                ->constrained('accounts')
                ->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['store_id', 'mapping_key']);
            $table->index(['store_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_mappings');
        Schema::dropIfExists('store_account_packs');
        Schema::dropIfExists('account_pack_items');
        Schema::dropIfExists('account_packs');
    }
};
