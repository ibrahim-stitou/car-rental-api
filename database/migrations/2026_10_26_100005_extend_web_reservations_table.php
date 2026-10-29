<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Full request workflow: new → contacted → converted | rejected | cancelled | expired
     * (+ awaiting_payment reserved for online payment). Status becomes a plain
     * string so future states need no enum migration.
     */
    public function up(): void
    {
        Schema::table('web_reservations', function (Blueprint $table) {
            $table->uuid('client_id')->nullable()->after('vehicle_id');
            $table->uuid('agency_id')->nullable()->after('client_id');
            $table->uuid('return_agency_id')->nullable()->after('agency_id');
            $table->uuid('pickup_point_id')->nullable()->after('return_agency_id');
            $table->string('tracking_token', 64)->nullable()->unique()->after('reference');
            $table->unsignedTinyInteger('driver_age')->nullable()->after('phone');
            $table->string('flight_number', 20)->nullable()->after('driver_age');
            $table->boolean('delivery_requested')->default(false)->after('pickup_location');
            $table->string('delivery_address')->nullable()->after('delivery_requested');
            $table->json('extras')->nullable()->after('message');
            $table->decimal('estimated_total', 10, 2)->nullable()->after('extras');
            $table->char('currency', 3)->default('MAD')->after('estimated_total');
            $table->string('locale', 5)->default('fr')->after('currency');
            $table->uuid('assigned_to')->nullable()->after('status');
            $table->timestamp('contacted_at')->nullable()->after('assigned_to');
            $table->uuid('handled_by')->nullable()->after('contacted_at');
            $table->timestamp('handled_at')->nullable()->after('handled_by');
            $table->string('rejection_code', 50)->nullable()->after('handled_at');
            $table->string('payment_status', 20)->default('none')->after('reservation_id');
            $table->decimal('amount_due_online', 10, 2)->nullable()->after('payment_status');
            $table->timestamp('consent_at')->nullable()->after('ip_address');
            $table->json('utm')->nullable()->after('consent_at');

            $table->foreign('client_id')->references('id')->on('clients')->onDelete('set null');
            $table->foreign('agency_id')->references('id')->on('agencies')->onDelete('set null');
            $table->foreign('return_agency_id')->references('id')->on('agencies')->onDelete('set null');
            $table->foreign('pickup_point_id')->references('id')->on('agency_pickup_points')->onDelete('set null');
            $table->foreign('assigned_to')->references('id')->on('users')->onDelete('set null');
            $table->foreign('handled_by')->references('id')->on('users')->onDelete('set null');
            $table->index(['agency_id', 'status']);
        });

        Schema::table('web_reservations', function (Blueprint $table) {
            $table->string('status', 30)->default('new')->change();
        });

        DB::table('web_reservations')->where('status', 'pending')->update(['status' => 'new']);
        DB::table('web_reservations')->where('status', 'approved')->update(['status' => 'converted']);

        // Existing requests: pickup agency = vehicle's agency, plus a tracking token
        foreach (DB::table('web_reservations')->get(['id', 'vehicle_id']) as $request) {
            DB::table('web_reservations')->where('id', $request->id)->update([
                'agency_id'      => DB::table('vehicles')->where('id', $request->vehicle_id)->value('agency_id'),
                'tracking_token' => Str::random(48),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('web_reservations')->whereIn('status', ['new', 'contacted'])->update(['status' => 'pending']);
        DB::table('web_reservations')->whereIn('status', ['cancelled', 'expired', 'awaiting_payment'])->update(['status' => 'rejected']);

        Schema::table('web_reservations', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'rejected', 'converted'])->default('pending')->change();
        });

        Schema::table('web_reservations', function (Blueprint $table) {
            $table->dropForeign(['client_id']);
            $table->dropForeign(['agency_id']);
            $table->dropForeign(['return_agency_id']);
            $table->dropForeign(['pickup_point_id']);
            $table->dropForeign(['assigned_to']);
            $table->dropForeign(['handled_by']);
            $table->dropIndex(['agency_id', 'status']);
            $table->dropUnique(['tracking_token']);
            $table->dropColumn([
                'client_id', 'agency_id', 'return_agency_id', 'pickup_point_id', 'tracking_token',
                'driver_age', 'flight_number', 'delivery_requested', 'delivery_address', 'extras',
                'estimated_total', 'currency', 'locale', 'assigned_to', 'contacted_at', 'handled_by',
                'handled_at', 'rejection_code', 'payment_status', 'amount_due_online', 'consent_at', 'utm',
            ]);
        });
    }
};
