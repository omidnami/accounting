<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->boolean('allow_presale')
                ->default(true)
                ->after('is_active');
            $table->foreignId('default_supplier_id')
                ->nullable()
                ->after('allow_presale')
                ->constrained('suppliers')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_supplier_id');
            $table->dropColumn('allow_presale');
        });
    }
};
