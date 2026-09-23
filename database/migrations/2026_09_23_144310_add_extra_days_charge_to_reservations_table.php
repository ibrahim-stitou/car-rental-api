<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            // Extra days confirmed by the agent at closure for a late return
            // (agent picks how many of the detected late days to actually bill,
            // 0..detected — never all-or-nothing) and the resulting amount,
            // computed from the vehicle's day/hour rate. Kept separate from the
            // free-form `additional_fees` field so the closure screen can show
            // exactly what was charged for lateness vs. other miscellaneous fees.
            $table->unsignedSmallInteger('extra_days_charged')->nullable()->after('actual_return_date');
            $table->decimal('extra_days_amount', 10, 2)->nullable()->after('extra_days_charged');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['extra_days_charged', 'extra_days_amount']);
        });
    }
};
