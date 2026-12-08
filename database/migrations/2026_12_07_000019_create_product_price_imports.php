<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_price_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('file_name');
            $table->string('file_hash', 64)->unique();
            $table->unsignedInteger('rows_count')->default(0);
            $table->unsignedInteger('changed_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_imports');
    }
};
