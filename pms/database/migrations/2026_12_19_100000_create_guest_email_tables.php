<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emails automáticos al huésped:
 * - guest_email_rules: por alojamiento y tipo (confirmación, recordatorio,
 *   instrucciones de llegada, reseña), si se envía, cuántos días antes o
 *   después, a qué hora local y si también a las reservas de canales.
 * - guest_email_templates: asunto y texto propios por tipo e idioma. Sin fila,
 *   se usa el texto por defecto (traducido).
 * - guest_email_logs: cada envío (automático o manual). Un automático ya
 *   enviado no se repite.
 * - properties: enlace para dejar reseña y email de respuesta.
 * - reservations: idioma del huésped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_email_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 16);                         // confirmation | reminder | arrival | review
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('offset_days')->default(1);
            $table->unsignedTinyInteger('send_hour')->default(10);
            $table->boolean('include_channels')->default(true);  // también reservas de Booking, Airbnb…
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'kind']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('guest_email_rules');

        Schema::create('guest_email_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 16);
            $table->string('locale', 5);
            $table->string('subject', 200);
            $table->text('body');
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'kind', 'locale']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('guest_email_templates');

        Schema::create('guest_email_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->string('kind', 16);
            $table->boolean('manual')->default(false);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('to')->nullable();
            $table->string('subject', 250)->nullable();
            $table->string('status', 8);                        // sent | failed | skipped
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('guest_email_logs');

        Schema::table('properties', function (Blueprint $table) {
            $table->string('review_url', 500)->nullable();
            $table->string('reply_to')->nullable();
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('locale', 5)->nullable();            // null = español
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('locale'));
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn(['review_url', 'reply_to']));
        Schema::dropIfExists('guest_email_logs');
        Schema::dropIfExists('guest_email_templates');
        Schema::dropIfExists('guest_email_rules');
    }
};
