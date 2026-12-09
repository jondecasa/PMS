<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\GuestEmails\GuestEmails;
use App\Modules\Properties\Models\Property;
use App\Modules\Surveys\Models\SurveyQuestion;
use App\Modules\Surveys\Surveys;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Configuración → Encuestas: preguntas de cada alojamiento y resultados. */
class SurveysController extends Controller
{
    public function __construct(private Surveys $surveys) {}

    /** Datos de la pestaña (prop diferida de Configuración). */
    public static function data(): array
    {
        $surveys = app(Surveys::class);
        $emails = app(GuestEmails::class);

        return [
            'max_score' => Surveys::MAX_SCORE,
            'properties' => Property::orderBy('name')->get()->map(fn (Property $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'email_enabled' => $emails->rule($p->id, 'survey')->enabled,
                'questions' => $surveys->questions($p->id)->map(fn (SurveyQuestion $q) => $q->only('id', 'text', 'text_en', 'active'))->values(),
            ]),
        ];
    }

    public function store(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $this->surveys->questions($property->id); // las de por defecto, si aún no tiene
        SurveyQuestion::create($data + ['property_id' => $property->id, 'sort' => (int) SurveyQuestion::where('property_id', $property->id)->max('sort') + 1]);

        return back()->with('success', __('Pregunta añadida.'));
    }

    public function update(Request $request, Property $property, SurveyQuestion $question): RedirectResponse
    {
        abort_unless($question->property_id === $property->id, 404);
        $question->update($request->validate($this->rules() + ['active' => ['sometimes', 'boolean']]));

        return back()->with('success', __('Pregunta guardada.'));
    }

    public function destroy(Property $property, SurveyQuestion $question): RedirectResponse
    {
        abort_unless($question->property_id === $property->id, 404);
        // Las respuestas ya recibidas conservan el texto de la pregunta.
        $question->delete();

        return back()->with('success', __('Pregunta borrada. Las respuestas ya recibidas se conservan.'));
    }

    /** Nuevo orden: ids de todas las preguntas del alojamiento. */
    public function reorder(Request $request, Property $property): RedirectResponse
    {
        $own = SurveyQuestion::where('property_id', $property->id)->pluck('id')->all();
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['uuid', Rule::in($own)]])['ids'];
        DB::transaction(function () use ($ids) {
            foreach (array_values($ids) as $i => $id) {
                SurveyQuestion::whereKey($id)->update(['sort' => $i]);
            }
        });

        return back();
    }

    /** Resultados de los últimos N días (por fecha de envío). */
    public function results(Request $request, Property $property): JsonResponse
    {
        $days = (int) $request->validate(['days' => ['nullable', 'integer', Rule::in([30, 90, 365])]])['days'] ?: 90;
        $to = CarbonImmutable::today();

        return response()->json($this->surveys->results($property->id, $to->subDays($days - 1), $to));
    }

    private function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:200'],
            'text_en' => ['nullable', 'string', 'max:200'],
        ];
    }
}
