<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->foreignId('module_id')
                ->nullable()
                ->constrained('modules')
                ->nullOnDelete();
            $table->string('code', 120)->unique();
            $table->string('label', 120);
            $table->string('type', 20)->default('item');
            $table->string('icon_key', 60)->nullable();
            $table->string('route_name', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('permission_logic', 10)->default('any');
            $table->unsignedInteger('source_version')->default(1);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['module_id', 'is_active'], 'menu_items_module_active_index');
        });

        Schema::create('menu_item_placements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('menu_item_id')
                ->constrained('menu_items')
                ->cascadeOnDelete();
            $table->string('surface', 30);
            $table->foreignId('parent_menu_item_id')
                ->nullable()
                ->constrained('menu_items')
                ->nullOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['menu_item_id', 'surface'],
                'menu_placements_item_surface_unique',
            );
            $table->index(
                ['surface', 'parent_menu_item_id', 'sort_order'],
                'menu_placements_surface_parent_sort_index',
            );
        });

        Schema::create('menu_item_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('menu_item_id')
                ->constrained('menu_items')
                ->cascadeOnDelete();
            $table->foreignId('permission_id')
                ->constrained('permissions')
                ->cascadeOnDelete();
            $table->timestamps();

            $table->unique(
                ['menu_item_id', 'permission_id'],
                'menu_item_permissions_item_permission_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_item_permissions');
        Schema::dropIfExists('menu_item_placements');
        Schema::dropIfExists('menu_items');
    }
};
