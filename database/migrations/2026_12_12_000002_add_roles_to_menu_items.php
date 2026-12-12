<?php

use App\Modules\NavigationSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('menu_items', 'roles')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->json('roles')
                    ->nullable()
                    ->after('permission_logic');
            });
        }

        if (Schema::hasTable('modules')
            && DB::table('modules')->where('code', 'core')->exists()) {
            app(NavigationSynchronizer::class)->sync('core');
        }
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropColumn('roles');
        });
    }
};
