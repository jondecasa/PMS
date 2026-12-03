<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué cliente (y celda) es dueño de cada cuenta conectada de Stripe. Los
 * webhooks de Connect llegan a un único punto y solo traen el id de cuenta:
 * con esto se enrutan al cliente correcto sin leer datos de otros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connected_accounts', function (Blueprint $table) {
            $table->string('stripe_account_id', 64)->primary();
            $table->uuid('tenant_id');
            $table->string('cell_id', 64);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connected_accounts');
    }
};
