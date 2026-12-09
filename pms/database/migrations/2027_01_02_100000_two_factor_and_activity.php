<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doble factor al entrar y registro de actividad.
 *
 * - users.two_factor_*: secreto TOTP (cifrado), códigos de recuperación
 *   (cifrados, de un solo uso), cuándo se confirmó y el último intervalo
 *   usado (un código no vale dos veces). two_factor_required: el
 *   administrador obliga a ese usuario a activarlo.
 * - activity_log: quién hizo qué y cuándo (accesos, reservas, cobros,
 *   facturas, equipo y configuración), con los cambios y la IP. Se conserva un año.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('two_factor_secret')->nullable();
            $t->text('two_factor_recovery_codes')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->unsignedBigInteger('two_factor_last_step')->nullable();
            $t->boolean('two_factor_required')->default(false);
        });

        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            Rls::column($table);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 120)->nullable();    // por si el usuario se borra
            $table->string('event', 60);                      // reservation.updated, auth.login…
            $table->string('subject_type', 40)->nullable();   // reservation, payment, invoice…
            $table->string('subject_id', 40)->nullable();
            $table->string('subject_label', 160)->nullable(); // código de reserva, n.º de factura…
            $table->uuid('property_id')->nullable();
            $table->json('changes')->nullable();              // campo => [antes, después]
            $table->json('context')->nullable();              // email intentado, motivo…
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->index(['tenant_id', 'subject_type', 'subject_id']);
        });
        Rls::enable('activity_log');
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_step', 'two_factor_required']));
    }
};
