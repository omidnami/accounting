<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table): void {
            $table->enum('status', [
                'pending',
                'confirmed',
                'bounced',
                'cancelled',
                'reversed',
            ])->default('pending')->change();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->enum('status', [
                'pending',
                'confirmed',
                'bounced',
                'cancelled',
                'reversed',
            ])->default('pending')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('receipts')->where('status', 'reversed')->exists()
            || DB::table('payments')->where('status', 'reversed')->exists()) {
            throw new RuntimeException('Rollback blocked: reversed treasury documents exist.');
        }

        Schema::table('receipts', function (Blueprint $table): void {
            $table->enum('status', [
                'pending',
                'confirmed',
                'bounced',
                'cancelled',
            ])->default('pending')->change();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->enum('status', [
                'pending',
                'confirmed',
                'bounced',
                'cancelled',
            ])->default('pending')->change();
        });
    }
};
