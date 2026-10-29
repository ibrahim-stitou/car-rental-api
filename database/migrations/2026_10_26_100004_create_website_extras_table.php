<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rentable options shown on the website (additional driver, child seat…).
     */
    public function up(): void
    {
        Schema::create('website_extras', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 50)->unique();
            $table->json('label');
            $table->json('description')->nullable();
            $table->enum('pricing', ['per_day', 'per_rental'])->default('per_day');
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedTinyInteger('max_quantity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_extras');
    }
};
