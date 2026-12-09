<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encuesta de satisfacción:
 * - survey_questions: preguntas de cada alojamiento (puntuación de 0 a 5).
 * - surveys: una por reserva, con el enlace secreto (solo su hash) y la respuesta.
 * - survey_answers: puntuación de cada pregunta, con el texto tal cual se preguntó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('survey_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('text', 200);
            $table->string('text_en', 200)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'sort']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('survey_questions');

        Schema::create('surveys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('reservation_id');
            $table->string('token_hash', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->decimal('score', 3, 2)->nullable();      // media de las puntuaciones
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'reservation_id']);
            $table->index('token_hash');
            $table->index(['tenant_id', 'property_id', 'answered_at']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('surveys');

        Schema::create('survey_answers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('survey_id');
            $table->uuid('question_id')->nullable();          // la pregunta puede borrarse después
            $table->string('question', 200);
            $table->unsignedTinyInteger('score');             // 0 a 5
            $table->timestamps();

            $table->index(['tenant_id', 'question_id']);
            $table->foreign(['tenant_id', 'survey_id'])->references(['tenant_id', 'id'])->on('surveys')->cascadeOnDelete();
        });
        Rls::enable('survey_answers');
    }

    public function down(): void
    {
        Schema::dropIfExists('survey_answers');
        Schema::dropIfExists('surveys');
        Schema::dropIfExists('survey_questions');
    }
};
