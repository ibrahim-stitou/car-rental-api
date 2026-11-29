<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Like maintenances and claims, insurances, vignettes and technical
 * inspections can now record their cost as a linked expense.
 */
return new class extends Migration
{
    private const TABLES = ['insurances', 'vignettes', 'technical_inspections'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('expense_id')->nullable()->after('vehicle_id');
                $table->foreign('expense_id')->references('id')->on('expenses')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['expense_id']);
                $table->dropColumn('expense_id');
            });
        }
    }
};
