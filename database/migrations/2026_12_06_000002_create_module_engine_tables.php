<?php

use App\Enums\ModuleStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 80)->unique();
            $table->string('label', 120);
            $table->boolean('is_core')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('source_key', 80)->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'is_core'], 'modules_active_core_index');
        });

        Schema::create('module_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('module_id')
                ->constrained('modules')
                ->cascadeOnDelete();
            $table->string('version', 30);
            $table->string('provider_class', 255)->nullable();
            $table->string('core_constraint', 60)->default('*');
            $table->json('manifest_json')->nullable();
            $table->string('manifest_hash', 64);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['module_id', 'version'], 'module_versions_module_version_unique');
        });

        Schema::table('modules', function (Blueprint $table): void {
            $table->foreign('current_version_id', 'modules_current_version_fk')
                ->references('id')
                ->on('module_versions')
                ->nullOnDelete();
        });

        Schema::create('module_dependencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('module_version_id')
                ->constrained('module_versions')
                ->cascadeOnDelete();
            $table->string('dependency_module_code', 80);
            $table->string('version_constraint', 60)->default('*');
            $table->boolean('required')->default(true);
            $table->timestamps();

            $table->unique(
                ['module_version_id', 'dependency_module_code'],
                'module_dependencies_version_code_unique',
            );
        });

        Schema::create('module_schema_migrations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('module_version_id')
                ->constrained('module_versions')
                ->cascadeOnDelete();
            $table->string('migration_name', 255);
            $table->string('checksum', 64);
            $table->unsignedInteger('batch')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('applied_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(
                ['module_version_id', 'migration_name'],
                'module_schema_migrations_version_name_unique',
            );
        });

        Schema::create('module_lifecycle_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('module_id')->constrained('modules')->restrictOnDelete();
            $table->string('operation', 30);
            $table->string('status', 20)->default('pending');
            $table->string('idempotency_key', 120)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('from_version', 30)->nullable();
            $table->string('to_version', 30)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('error_code', 60)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['store_id', 'module_id', 'idempotency_key'],
                'module_operations_store_module_key_unique',
            );
            $table->index(['module_id', 'status'], 'module_operations_module_status_index');
        });

        Schema::create('module_lifecycle_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('operation_id')
                ->constrained('module_lifecycle_operations')
                ->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('module_id')->constrained('modules')->restrictOnDelete();
            $table->string('event', 60);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['module_id', 'created_at'], 'module_events_module_created_index');
        });

        Schema::table('store_modules', function (Blueprint $table): void {
            $table->foreignId('module_id')
                ->nullable()
                ->after('module')
                ->constrained('modules')
                ->nullOnDelete();
            $table->string('status', 20)->default('disabled')->after('enabled');
            $table->unsignedBigInteger('installed_module_version_id')->nullable()->after('status');
            $table->unsignedBigInteger('target_module_version_id')->nullable()->after('installed_module_version_id');
            $table->json('settings_json')->nullable()->after('target_module_version_id');
            $table->string('installed_manifest_hash', 64)->nullable()->after('settings_json');
            $table->timestamp('installed_at')->nullable()->after('installed_manifest_hash');
            $table->timestamp('enabled_at')->nullable()->after('installed_at');
            $table->timestamp('disabled_at')->nullable()->after('enabled_at');
            $table->unsignedBigInteger('lock_version')->default(0)->after('disabled_at');
            $table->foreignId('updated_by')->nullable()->after('lock_version')->constrained('users')->nullOnDelete();
            $table->string('last_error_code', 60)->nullable()->after('updated_by');
            $table->text('last_error_message')->nullable()->after('last_error_code');

            $table->index(['module_id', 'status'], 'store_modules_module_status_index');
        });

        DB::table('store_modules')->update([
            'status' => DB::raw("CASE WHEN enabled = 1 THEN 'enabled' ELSE 'disabled' END"),
        ]);

        DB::table('store_modules')
            ->where('status', ModuleStatus::Enabled->value)
            ->whereNull('enabled_at')
            ->update(['enabled_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('store_modules', function (Blueprint $table): void {
            $table->dropIndex('store_modules_module_status_index');
            $table->dropConstrainedForeignId('module_id');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn([
                'status',
                'installed_module_version_id',
                'target_module_version_id',
                'settings_json',
                'installed_manifest_hash',
                'installed_at',
                'enabled_at',
                'disabled_at',
                'lock_version',
                'last_error_code',
                'last_error_message',
            ]);
        });

        DB::table('modules')->update(['current_version_id' => null]);
        Schema::dropIfExists('module_lifecycle_events');
        Schema::dropIfExists('module_lifecycle_operations');
        Schema::dropIfExists('module_schema_migrations');
        Schema::dropIfExists('module_dependencies');
        Schema::dropIfExists('module_versions');
        Schema::dropIfExists('modules');
    }
};
