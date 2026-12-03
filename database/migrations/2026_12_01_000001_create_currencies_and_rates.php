<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table) {
                $table->id();
                $table->char('code', 3)->unique();
                $table->string('name', 100);
                $table->string('symbol', 10)->nullable();
                $table->unsignedTinyInteger('precision')->default(2);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('currency_rates')) {
            Schema::create('currency_rates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('base_currency_id')
                    ->constrained('currencies')
                    ->restrictOnDelete();
                $table->foreignId('quote_currency_id')
                    ->constrained('currencies')
                    ->restrictOnDelete();
                $table->decimal('rate', 28, 8);
                $table->dateTime('effective_at');
                $table->string('source', 50)->nullable();
                $table->timestamps();

                $table->unique(['base_currency_id', 'quote_currency_id', 'effective_at'], 'currency_rates_pair_date_unique');
                $table->index(['quote_currency_id', 'effective_at']);
            });
        }

        if (! DB::table('currencies')->where('code', 'IRR')->exists()) {
            DB::table('currencies')->insert([
                'code' => 'IRR',
                'name' => 'ریال ایران',
                'symbol' => '﷼',
                'precision' => 2,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_rates');
        Schema::dropIfExists('currencies');
    }
};
