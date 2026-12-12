<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitación por email al equipo: el usuario se crea sin contraseña conocida
 * y entra por primera vez con el enlace, donde elige la suya. Del enlace solo
 * se guarda la huella (SHA-256); caduca a los 7 días y se puede reenviar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('invitation_hash', 64)->nullable()->unique();
            $table->timestamp('invited_at')->nullable();
            $table->unsignedBigInteger('invited_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['invitation_hash', 'invited_at', 'invited_by']));
    }
};
