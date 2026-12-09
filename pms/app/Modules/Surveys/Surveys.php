<?php

namespace App\Modules\Surveys;

use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyAnswer;
use App\Modules\Surveys\Models\SurveyQuestion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Encuesta de satisfacción: cada alojamiento configura sus preguntas (se
 * puntúan de 0 a 5) y el email «Encuesta de satisfacción» lleva al huésped un
 * enlace secreto ({enlace_encuesta}) para contestarla una sola vez.
 *
 * Seguridad del enlace: token aleatorio de 48 caracteres y solo su SHA-256 en
 * la base de datos; se busca en el subdominio del cliente; generar uno nuevo
 * anula el anterior; caduca a los DAYS días del envío.
 */
class Surveys
{
    public const DAYS = 60;

    public const MAX_SCORE = 5;

    /** Preguntas con las que empieza cada alojamiento (español e inglés). */
    public const DEFAULT_QUESTIONS = [
        ['Limpieza', 'Cleanliness'],
        ['Atención del personal', 'Staff'],
        ['Comodidad', 'Comfort'],
        ['Ubicación', 'Location'],
        ['Relación calidad-precio', 'Value for money'],
        ['¿Nos recomendarías?', 'Would you recommend us?'],
    ];

    /** Preguntas del alojamiento; la primera vez se crean las de por defecto. @return Collection<int, SurveyQuestion> */
    public function questions(string $propertyId, bool $onlyActive = false): Collection
    {
        if (! SurveyQuestion::where('property_id', $propertyId)->exists()) {
            foreach (self::DEFAULT_QUESTIONS as $i => [$es, $en]) {
                SurveyQuestion::create(['property_id' => $propertyId, 'text' => $es, 'text_en' => $en, 'sort' => $i]);
            }
        }

        return SurveyQuestion::where('property_id', $propertyId)->when($onlyActive, fn ($q) => $q->where('active', true))
            ->orderBy('sort')->orderBy('created_at')->get();
    }

    /**
     * Enlace de la encuesta de una reserva (nuevo: anula el anterior). Si ya
     * la contestó, devuelve null.
     */
    public function issueLink(Reservation $r): ?string
    {
        $this->questions($r->property_id); // las de por defecto, si el alojamiento aún no tiene
        $survey = Survey::firstOrNew(['reservation_id' => $r->id], ['property_id' => $r->property_id]);
        if ($survey->answered_at) {
            return null;
        }
        $token = Str::random(48);
        $survey->forceFill(['token_hash' => self::hash($token), 'sent_at' => now()])->save();

        return url("/encuesta/{$token}");
    }

    /** Encuesta de un enlace válido (sin contestar y sin caducar), o null. */
    public function find(string $token): ?Survey
    {
        if (strlen($token) !== 48) {
            return null;
        }

        return Survey::with('reservation:id,holder_name,arrival,departure,unit_id,property_id,locale', 'reservation.property:id,name,review_url')
            ->where('token_hash', self::hash($token))
            ->where('sent_at', '>=', now()->subDays(self::DAYS))
            ->first();
    }

    /**
     * Guarda la respuesta. $scores: puntuación por id de pregunta (todas las
     * activas, de 0 a 5).
     *
     * @param  array<string, int|string>  $scores
     */
    public function answer(Survey $survey, array $scores, ?string $comment): Survey
    {
        $survey = DB::transaction(function () use ($survey, $scores, $comment) {
            $survey = Survey::lockForUpdate()->findOrFail($survey->id);
            if ($survey->answered_at) {
                throw new UnitNotAvailable(__('Esta encuesta ya está contestada. ¡Gracias!'));
            }
            $questions = $this->questions($survey->property_id, true);
            foreach ($questions as $q) {
                $s = $scores[$q->id] ?? null;
                if (! is_numeric($s) || (int) $s < 0 || (int) $s > self::MAX_SCORE) {
                    throw new UnitNotAvailable(__('Puntúa todas las preguntas, de 0 a 5.'));
                }
                SurveyAnswer::create(['survey_id' => $survey->id, 'question_id' => $q->id, 'question' => $q->text, 'score' => (int) $s]);
            }
            $avg = $questions->isEmpty() ? null : $questions->avg(fn ($q) => (int) $scores[$q->id]);
            $survey->forceFill([
                'answered_at' => now(),
                'score' => $avg === null ? null : number_format($avg, 2, '.', ''),
                'comment' => filled($comment) ? mb_substr(trim($comment), 0, 2000) : null,
            ])->save();

            return $survey;
        });
        app(\App\Modules\Mail\MailAlerts::class)->lowSurvey($survey);

        return $survey;
    }

    /**
     * Resultados de un alojamiento entre dos fechas (de envío): totales, media
     * por pregunta y las últimas respuestas.
     */
    public function results(string $propertyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $base = Survey::where('property_id', $propertyId)->whereBetween('sent_at', [$from->startOfDay(), $to->endOfDay()]);
        $sent = (clone $base)->count();
        $answered = (clone $base)->whereNotNull('answered_at');
        $count = (clone $answered)->count();
        $ids = (clone $answered)->pluck('id');
        $order = $this->questions($propertyId)->pluck('text')->flip();

        $byQuestion = SurveyAnswer::whereIn('survey_id', $ids)
            ->selectRaw('question, avg(score) as avg, count(*) as n')->groupBy('question')->get()
            // En el orden de las preguntas actuales; las que ya no existen, al final.
            ->sortBy(fn ($a) => $order[$a->question] ?? PHP_INT_MAX)->values()
            ->map(fn ($a) => ['question' => $a->question, 'average' => round((float) $a->avg, 2), 'count' => (int) $a->n]);

        $latest = (clone $answered)->with('reservation:id,code,holder_name,unit_id', 'reservation.unit:id,name', 'answers')
            ->latest('answered_at')->limit(20)->get()
            ->map(fn (Survey $s) => [
                'id' => $s->id, 'answered_at' => $s->answered_at->toIso8601String(), 'score' => (float) $s->score, 'comment' => $s->comment,
                'reservation_id' => $s->reservation_id, 'code' => $s->reservation?->code, 'holder' => $s->reservation?->holder_name, 'unit' => $s->reservation?->unit?->name,
                'answers' => $s->answers->map(fn (SurveyAnswer $a) => ['question' => $a->question, 'score' => $a->score])->values(),
            ]);

        return [
            'sent' => $sent,
            'answered' => $count,
            'average' => $count ? round((float) (clone $answered)->avg('score'), 2) : null,
            'questions' => $byQuestion,
            'latest' => $latest,
        ];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
