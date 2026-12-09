<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mensajería con el huésped en un solo sitio:
 * - channel_messages: mensajes con el huésped de una OTA (Airbnb, Booking.com…) a través de Channex.
 * - whatsapp_messages.read_at y mail_messages.direction/user_id: leído y lo enviado desde la bandeja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('reservation_id');
            $table->string('booking_id', 64);                    // reserva en Channex
            $table->string('external_id', 128)->nullable();      // id del mensaje en Channex
            $table->string('direction', 3);                      // out | in
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('body');
            $table->string('status', 10);                        // sent | failed | received
            $table->text('error')->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'booking_id', 'external_id']);
            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('channel_messages');

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->timestamp('read_at')->nullable();
        });
        Schema::table('mail_messages', function (Blueprint $table) {
            $table->string('direction', 3)->default('in');
            $table->unsignedBigInteger('user_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_messages', fn (Blueprint $t) => $t->dropColumn(['direction', 'user_id']));
        Schema::table('whatsapp_messages', fn (Blueprint $t) => $t->dropColumn('read_at'));
        Schema::dropIfExists('channel_messages');
    }
};
