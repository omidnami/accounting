<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('party_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')
                ->nullable()
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 120);
            $table->string('module_code', 80)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('profile_schema_json')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['store_id', 'code']);
        });

        Schema::create('party_role_entity_types', function (Blueprint $table) {
            $table->foreignId('party_role_id')
                ->constrained('party_roles')
                ->cascadeOnDelete();
            $table->string('entity_type', 20);
            $table->primary(['party_role_id', 'entity_type']);
        });

        Schema::create('party_role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')
                ->constrained('parties')
                ->cascadeOnDelete();
            $table->foreignId('party_role_id')
                ->constrained('party_roles')
                ->restrictOnDelete();
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->json('profile_json')->nullable();
            $table->foreignId('assigned_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['party_id', 'party_role_id', 'valid_from']);
            $table->index(['party_id', 'is_active']);
            $table->index(['store_id', 'party_role_id', 'is_active']);
        });

        Schema::create('document_party_roles', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 80);
            $table->unsignedBigInteger('document_id');
            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();
            $table->foreignId('party_id')
                ->constrained('parties')
                ->restrictOnDelete();
            $table->foreignId('party_role_id')
                ->constrained('party_roles')
                ->restrictOnDelete();
            $table->foreignId('party_role_assignment_id')
                ->nullable()
                ->constrained('party_role_assignments')
                ->nullOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->foreignId('primary_party_id')
                ->nullable()
                ->constrained('parties')
                ->nullOnDelete();
            $table->json('party_role_snapshot')->nullable();
            $table->json('party_snapshot')->nullable();
            $table->date('assignment_valid_from')->nullable();
            $table->date('assignment_valid_to')->nullable();
            $table->date('document_date');
            $table->timestamp('captured_at')->nullable();
            $table->foreignId('captured_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['document_type', 'document_id']);
            $table->index(['party_id', 'party_role_id']);
        });

        $now = now();
        $roleIds = [];

        foreach ([
            ['code' => 'customer', 'name' => 'مشتری'],
            ['code' => 'supplier', 'name' => 'تأمین‌کننده'],
        ] as $role) {
            $roleIds[$role['code']] = DB::table('party_roles')->insertGetId([
                'store_id' => null,
                'code' => $role['code'],
                'name' => $role['name'],
                'is_system' => true,
                'is_active' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach (['individual', 'organization'] as $entityType) {
                DB::table('party_role_entity_types')->insert([
                    'party_role_id' => $roleIds[$role['code']],
                    'entity_type' => $entityType,
                ]);
            }
        }

        $customers = DB::table('customers')->get(['party_id', 'is_active']);

        foreach ($customers as $customer) {
            $party = DB::table('parties')->where('id', $customer->party_id)->first(['store_id']);

            if ($party === null) {
                continue;
            }

            DB::table('party_role_assignments')->insertOrIgnore([
                'party_id' => $customer->party_id,
                'party_role_id' => $roleIds['customer'],
                'store_id' => $party->store_id,
                'is_active' => (bool) $customer->is_active,
                'valid_from' => $now->toDateString(),
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $suppliers = DB::table('suppliers')->get(['party_id', 'is_active']);

        foreach ($suppliers as $supplier) {
            $party = DB::table('parties')->where('id', $supplier->party_id)->first(['store_id']);

            if ($party === null) {
                continue;
            }

            DB::table('party_role_assignments')->insertOrIgnore([
                'party_id' => $supplier->party_id,
                'party_role_id' => $roleIds['supplier'],
                'store_id' => $party->store_id,
                'is_active' => (bool) $supplier->is_active,
                'valid_from' => $now->toDateString(),
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_party_roles');
        Schema::dropIfExists('party_role_assignments');
        Schema::dropIfExists('party_role_entity_types');
        Schema::dropIfExists('party_roles');
    }
};
