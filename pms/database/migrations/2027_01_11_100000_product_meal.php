<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Productos que son una comida (desayuno, comida o cena): cuentan en el informe de régimen. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('meal', 10)->nullable(); // breakfast | lunch | dinner
        });
        // Los desayunos y cenas que ya había, por el nombre.
        DB::table('products')->where('category', 'restauracion')->whereRaw("(lower(name) like '%desayuno%' or lower(name) like '%breakfast%')")->update(['meal' => 'breakfast']);
        DB::table('products')->where('category', 'restauracion')->whereRaw("(lower(name) like '%cena%' or lower(name) like '%dinner%')")->update(['meal' => 'dinner']);
        DB::table('products')->where('category', 'restauracion')->whereRaw("(lower(name) like '%comida%' or lower(name) like '%almuerzo%' or lower(name) like '%lunch%')")->update(['meal' => 'lunch']);
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('meal'));
    }
};
