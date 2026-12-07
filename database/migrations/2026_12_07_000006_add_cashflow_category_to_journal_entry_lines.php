<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table): void {
            $table->string('cashflow_category', 30)
                ->nullable()
                ->after('description');

            $table->index(
                ['cashflow_category'],
                'journal_entry_lines_cashflow_category_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table): void {
            $table->dropIndex('journal_entry_lines_cashflow_category_index');
            $table->dropColumn('cashflow_category');
        });
    }
};
