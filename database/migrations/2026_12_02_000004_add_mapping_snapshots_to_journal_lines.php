<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->string('mapping_key_snapshot', 80)->nullable();
            $table->string('account_pack_version_snapshot', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->dropColumn(['mapping_key_snapshot', 'account_pack_version_snapshot']);
        });
    }
};
