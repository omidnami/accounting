<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('cost_center_code_snapshot', 80)->nullable();
            $table->string('cost_center_name_snapshot', 150)->nullable();
            $table->string('profit_center_code_snapshot', 80)->nullable();
            $table->string('profit_center_name_snapshot', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn([
                'cost_center_code_snapshot',
                'cost_center_name_snapshot',
                'profit_center_code_snapshot',
                'profit_center_name_snapshot',
            ]);
        });
    }
};
