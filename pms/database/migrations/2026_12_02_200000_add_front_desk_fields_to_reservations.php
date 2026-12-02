<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Datos de recepción: entrada/salida, firma y estado del parte de viajeros (SES.Hospedajes). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('ses_status', 16)->default('pending'); // pending | queued | sent | failed
            $table->string('ses_reference', 40)->nullable();
            $table->timestamp('ses_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['checked_in_at', 'checked_out_at', 'signed_at', 'ses_status', 'ses_reference', 'ses_sent_at']);
        });
    }
};
