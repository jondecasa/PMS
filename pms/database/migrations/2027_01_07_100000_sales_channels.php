<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Canales de venta (Booking.com, Expedia, Airbnb…) conectados en cada
 * alojamiento a través de Channex. Con Channex de verdad es un reflejo de sus
 * conexiones (se actualiza al volver de conectarlas); en modo simulado se
 * guarda aquí el id del alojamiento en la OTA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('code', 12);                        // booking | expedia | airbnb | agoda | vrbo
            $table->string('channex_channel_id', 64)->nullable();
            $table->string('external_id', 64)->nullable();     // id del alojamiento en la OTA
            $table->string('title', 120)->nullable();          // nombre de la conexión en Channex
            $table->boolean('active')->default(true);
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'code']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('sales_channels');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_channels');
    }
};
