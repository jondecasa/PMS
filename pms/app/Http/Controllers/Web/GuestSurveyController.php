<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Surveys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Encuesta de satisfacción del huésped (pública, sin login, con enlace
 * secreto). Solo muestra el nombre de pila, el alojamiento y las fechas.
 */
class GuestSurveyController extends Controller
{
    public function __construct(private Surveys $surveys) {}

    public function show(string $token): Response
    {
        $s = $this->surveys->find($token) ?? abort(404);
        $r = $s->reservation;
        $locale = app()->getLocale();

        return Inertia::render('GuestSurvey', [
            'token' => $token,
            'property' => $r->property->name,
            'first_name' => explode(' ', trim($r->holder_name))[0],
            'arrival' => $r->arrival->toDateString(),
            'departure' => $r->departure->toDateString(),
            'answered' => (bool) $s->answered_at,
            'max_score' => Surveys::MAX_SCORE,
            'questions' => $s->answered_at ? [] : $this->surveys->questions($s->property_id, true)
                ->map(fn (SurveyQuestion $q) => ['id' => $q->id, 'text' => $q->textIn($locale)])->values(),
            // Con buena nota, se le invita a dejarla también en la web de reseñas.
            'review_url' => $s->answered_at && (float) $s->score >= 4 ? $r->property->review_url : null,
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $s = $this->surveys->find($token) ?? abort(404);
        $data = $request->validate([
            'scores' => ['required', 'array'],
            'scores.*' => ['integer', 'min:0', 'max:'.Surveys::MAX_SCORE],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $this->surveys->answer($s, $data['scores'], $data['comment'] ?? null);
        } catch (UnitNotAvailable $e) {
            throw ValidationException::withMessages(['scores' => $e->getMessage()]);
        }

        return back();
    }
}
