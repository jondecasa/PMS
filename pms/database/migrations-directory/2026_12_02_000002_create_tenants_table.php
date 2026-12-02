<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 63)->unique();        // subdominio: {slug}.pms.example
            $table->string('name');
            $table->string('cell_id', 64);
            $table->string('plan', 32)->default('esencial');
            $table->string('status', 16)->default('active'); // active | suspended | moving | closed
            $table->timestamps();

            $table->foreign('cell_id')->references('id')->on('cells');
            $table->index('cell_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
