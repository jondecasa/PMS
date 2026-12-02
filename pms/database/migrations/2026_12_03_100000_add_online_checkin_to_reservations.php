<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Check-in online del huésped: enlace secreto (solo se guarda su hash),
 * cuándo lo completó y la hora de llegada prevista.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('checkin_token_hash', 64)->nullable();
            $table->timestamp('checkin_link_sent_at')->nullable();
            $table->timestamp('online_checkin_at')->nullable();
            $table->string('eta', 20)->nullable(); // franja de llegada elegida por el huésped

            $table->unique(['tenant_id', 'checkin_token_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'checkin_token_hash']);
            $table->dropColumn(['checkin_token_hash', 'checkin_link_sent_at', 'online_checkin_at', 'eta']);
        });
    }
};
