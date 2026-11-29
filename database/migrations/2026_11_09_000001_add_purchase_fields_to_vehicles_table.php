<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase of the vehicle: used to measure whether it has paid itself back
 * (revenue collected − expenses vs purchase price) and its impact on cash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->date('purchase_date')->nullable()->after('mileage');
            $table->decimal('purchase_price', 12, 2)->nullable()->after('purchase_date');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['purchase_date', 'purchase_price']);
        });
    }
};
