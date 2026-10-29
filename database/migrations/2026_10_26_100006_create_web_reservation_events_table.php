<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Timeline of a website request: status changes, calls, WhatsApp, e-mails, notes.
     */
    public function up(): void
    {
        Schema::create('web_reservation_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('web_reservation_id');
            $table->string('type', 30); // status_change, call, whatsapp, email, note, notification_sent
            $table->string('outcome', 50)->nullable();
            $table->text('body')->nullable();
            $table->json('meta')->nullable();
            $table->uuid('user_id')->nullable();
            $table->timestamps();

            $table->foreign('web_reservation_id')->references('id')->on('web_reservations')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');
            $table->index(['web_reservation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_reservation_events');
    }
};
