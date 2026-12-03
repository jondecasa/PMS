<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\GuestEmails\Models\GuestEmailTemplate;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Reservation;
use App\Support\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Emails al huésped: configuración por alojamiento y envío manual desde la reserva. */
class GuestEmailsController extends Controller
{
    public function __construct(private GuestEmails $emails) {}

    /** Datos de la pestaña «Emails» de Configuración. */
    public static function data(): array
    {
        $emails = app(GuestEmails::class);

        return [
            'placeholders' => GuestEmails::PLACEHOLDERS,
            'mailer' => config('mail.default'),
            'properties' => Property::orderBy('name')->get()->map(fn (Property $p) => [
                ...$p->only('id', 'name', 'review_url', 'reply_to'),
                'kinds' => collect(GuestEmails::KINDS)->map(function (string $kind) use ($emails, $p) {
                    $rule = $emails->rule($p->id, $kind);
                    $templates = [];
                    $defaults = [];
                    foreach (Locale::SUPPORTED as $locale) {
                        $templates[$locale] = $emails->template($p->id, $kind, $locale);
                        [$s, $b] = GuestEmails::defaultText($kind);
                        $defaults[$locale] = ['subject' => __($s, [], $locale), 'body' => __($b, [], $locale)];
                    }

                    return [
                        'kind' => $kind,
                        ...$rule->only('enabled', 'offset_days', 'send_hour', 'include_channels'),
                        'templates' => $templates,
                        'defaults' => $defaults,
                    ];
                })->values(),
            ]),
        ];
    }

    public function updateProperty(Request $request, Property $property): RedirectResponse
    {
        $property->update($request->validate([
            'review_url' => ['nullable', 'url:https,http', 'max:500'],
            'reply_to' => ['nullable', 'email', 'max:190'],
        ]));

        return back()->with('success', __('Datos de los emails guardados.'));
    }

    public function updateKind(Request $request, Property $property, string $kind): RedirectResponse
    {
        abort_unless(in_array($kind, GuestEmails::KINDS, true), 404);
        $rules = [
            'enabled' => ['sometimes', 'nullable', 'boolean'],
            'offset_days' => ['required', 'integer', 'min:0', 'max:30'],
            'send_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'include_channels' => ['sometimes', 'nullable', 'boolean'],
        ];
        foreach (Locale::SUPPORTED as $l) {
            $rules["templates.{$l}.subject"] = ['required', 'string', 'max:200', $this->knownPlaceholders()];
            $rules["templates.{$l}.body"] = ['required', 'string', 'max:5000', $this->knownPlaceholders()];
        }
        $data = $request->validate($rules);
        $enabled = $request->boolean('enabled');

        if ($enabled && $kind === 'review' && ! $property->review_url
            && collect($data['templates'])->contains(fn ($t) => str_contains($t['body'], '{enlace_resena}'))) {
            throw ValidationException::withMessages(['enabled' => __('Para pedir reseñas, primero indica arriba el enlace donde dejarlas (Google, TripAdvisor…).')]);
        }

        DB::transaction(function () use ($property, $kind, $data, $enabled, $request) {
            GuestEmailRule::updateOrCreate(['property_id' => $property->id, 'kind' => $kind], [
                'enabled' => $enabled,
                'offset_days' => $data['offset_days'],
                'send_hour' => $data['send_hour'],
                'include_channels' => $request->boolean('include_channels'),
            ]);
            foreach (Locale::SUPPORTED as $locale) {
                [$s, $b] = GuestEmails::defaultText($kind);
                $t = $data['templates'][$locale];
                $q = GuestEmailTemplate::where('property_id', $property->id)->where('kind', $kind)->where('locale', $locale);
                // Igual que el texto por defecto: no se guarda (así le llegan las mejoras futuras).
                if (trim($t['subject']) === __($s, [], $locale) && $this->same($t['body'], __($b, [], $locale))) {
                    $q->delete();
                } else {
                    GuestEmailTemplate::updateOrCreate(
                        ['property_id' => $property->id, 'kind' => $kind, 'locale' => $locale],
                        ['subject' => trim($t['subject']), 'body' => rtrim(str_replace("\r\n", "\n", $t['body']))],
                    );
                }
            }
        });

        return back()->with('success', __('Email guardado.'));
    }

    /** Vista previa con una reserva real del alojamiento (la próxima) o una de ejemplo. */
    public function preview(Request $request, Property $property, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, GuestEmails::KINDS, true), 404);
        $data = $request->validate([
            'locale' => ['required', Rule::in(Locale::SUPPORTED)],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $r = (Reservation::where('property_id', $property->id)->where('status', Reservation::CONFIRMED)->whereDate('arrival', '>=', today())->orderBy('arrival')->first()
            ?? Reservation::where('property_id', $property->id)->upcoming()->orderBy('arrival')->first())?->replicate();
        if (! $r) {
            $unit = Unit::with('unitType')->where('property_id', $property->id)->first();
            abort_unless($unit, 422, __('Este alojamiento aún no tiene unidades.'));
            $r = new Reservation([
                'property_id' => $property->id, 'unit_id' => $unit->id, 'code' => 'R-EJEMPLO', 'holder_name' => 'Lucía Martín',
                'arrival' => today()->addDays(7), 'departure' => today()->addDays(10), 'adults' => 2, 'children' => 0,
                'total' => '330.00', 'paid' => '0', 'status' => Reservation::CONFIRMED, 'channel' => 'direct',
            ]);
            $r->setRelation('unit', $unit);
        }
        $r->locale = $data['locale'];
        $r->online_checkin_at = null;
        $r->setRelation('property', $property);

        return response()->json($this->emails->render($r, $kind, ['subject' => $data['subject'], 'body' => $data['body']], preview: true)
            + ['holder' => $r->holder_name, 'code' => $r->code]);
    }

    /** Envío manual desde la ficha de la reserva. */
    public function send(Request $request, Reservation $reservation): RedirectResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(GuestEmails::KINDS)]])['kind'];
        $log = $this->emails->send($reservation, $kind, manual: true, userId: $request->user()->id);

        return $log->status === 'sent'
            ? back()->with('success', __('Email enviado a :email.', ['email' => $log->to]))
            : back()->with('error', $log->error ?? __('No se pudo enviar el email.'));
    }

    public function locale(Request $request, Reservation $reservation): RedirectResponse
    {
        $reservation->update($request->validate(['locale' => ['required', Rule::in(Locale::SUPPORTED)]]));

        return back()->with('success', __('Idioma de los emails cambiado.'));
    }

    private function knownPlaceholders(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            preg_match_all('/\{([a-z_]+)\}/', (string) $value, $m);
            $unknown = array_diff($m[1], GuestEmails::PLACEHOLDERS);
            if ($unknown) {
                $fail(__('Marcador desconocido: :names. Los disponibles están debajo del texto.', ['names' => '{'.implode('}, {', $unknown).'}']));
            }
        };
    }

    private function same(string $a, string $b): bool
    {
        $norm = fn ($s) => rtrim(str_replace("\r\n", "\n", $s));

        return $norm($a) === $norm($b);
    }
}
