<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery / pickup points offered by an agency (airport, station, hotel…).
     * No fee is stored on purpose: the website only states that delivery fees
     * may apply, the manager sets them when converting the request.
     */
    public function up(): void
    {
        Schema::create('agency_pickup_points', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('agency_id');
            $table->json('name');
            $table->enum('type', ['airport', 'train_station', 'hotel', 'address', 'other'])->default('other');
            $table->string('address')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('agency_id')->references('id')->on('agencies')->onDelete('cascade');
            $table->index(['agency_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_pickup_points');
    }
};
