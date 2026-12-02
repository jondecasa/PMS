<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cells', function (Blueprint $table) {
            $table->string('id', 64)->primary();          // p. ej. cell-eu-1
            $table->string('name');
            $table->string('region', 32);                // p. ej. eu-west
            $table->string('base_url');                  // https://cell-eu-1.pms.example
            $table->string('status', 16)->default('open'); // open | full | draining | closed
            $table->unsignedInteger('capacity');
            $table->boolean('dedicated')->default(false); // celda exclusiva de un cliente grande
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cells');
    }
};
