<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('module_id')
                ->nullable()
                ->constrained('modules')
                ->nullOnDelete();
            $table->string('namespace', 80);
            $table->string('permission_key', 100);
            $table->string('code', 180)->unique();
            $table->string('label', 160);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(
                ['module_id', 'permission_key'],
                'permissions_module_key_unique',
            );
        });

        Schema::create('permission_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('permission_id')
                ->constrained('permissions')
                ->cascadeOnDelete();
            $table->string('scope', 20);
            $table->timestamps();

            $table->unique(
                ['permission_id', 'scope'],
                'permission_scopes_permission_scope_unique',
            );
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('label', 100);
            $table->string('description', 500)->nullable();
            $table->boolean('is_system')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')
                ->constrained('roles')
                ->cascadeOnDelete();
            $table->foreignId('permission_id')
                ->constrained('permissions')
                ->cascadeOnDelete();
            $table->string('scope', 20)->default('store');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['role_id', 'permission_id'],
                'role_permissions_role_permission_unique',
            );
            $table->index(
                ['permission_id', 'scope'],
                'role_permissions_permission_scope_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permission_scopes');
        Schema::dropIfExists('permissions');
    }
};
