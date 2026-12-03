<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('party_roles', 'store_scope_id')) {
            Schema::table('party_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('store_scope_id')->default(0)->after('store_id');
            });
        }

        DB::table('party_roles')->update([
            'store_scope_id' => DB::raw('COALESCE(store_id, 0)'),
        ]);

        if (! Schema::hasIndex('party_roles', 'party_roles_store_id_index')) {
            Schema::table('party_roles', function (Blueprint $table) {
                $table->index('store_id', 'party_roles_store_id_index');
            });
        }

        if (Schema::hasIndex('party_roles', 'party_roles_store_id_code_unique')) {
            Schema::table('party_roles', function (Blueprint $table) {
                $table->dropUnique(['store_id', 'code']);
            });
        }

        if (! Schema::hasIndex('party_roles', 'party_roles_store_scope_id_code_unique')) {
            Schema::table('party_roles', function (Blueprint $table) {
                $table->unique(['store_scope_id', 'code']);
            });
        }

        $duplicates = DB::table('document_party_roles')
            ->select('document_type', 'document_id', 'party_id', 'party_role_id')
            ->groupBy('document_type', 'document_id', 'party_id', 'party_role_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $ids = DB::table('document_party_roles')
                ->where('document_type', $duplicate->document_type)
                ->where('document_id', $duplicate->document_id)
                ->where('party_id', $duplicate->party_id)
                ->where('party_role_id', $duplicate->party_role_id)
                ->orderBy('id')
                ->pluck('id');

            DB::table('document_party_roles')->whereIn('id', $ids->slice(1)->all())->delete();
        }

        Schema::table('document_party_roles', function (Blueprint $table) {
            $table->unique(
                ['document_type', 'document_id', 'party_id', 'party_role_id'],
                'document_party_roles_document_party_role_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('document_party_roles', function (Blueprint $table) {
            $table->dropUnique('document_party_roles_document_party_role_unique');
        });

        Schema::table('party_roles', function (Blueprint $table) {
            $table->dropUnique(['store_scope_id', 'code']);
            $table->dropColumn('store_scope_id');
            $table->unique(['store_id', 'code']);
        });
    }
};
