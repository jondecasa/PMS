<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Channels\ChannelError;
use App\Modules\Messaging\Messaging;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Mensajes: bandeja con las conversaciones con los huéspedes (WhatsApp, OTA y email). */
class MessagesController extends Controller
{
    public function __construct(private Messaging $messaging, private PropertyAccess $access) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['r' => ['nullable', 'uuid'], 'sin_leer' => ['nullable', 'boolean'], 'q' => ['nullable', 'string', 'max:80']]);
        $ids = $this->access->scopeIds($request);

        $current = null;
        if ($filters['r'] ?? null) {
            $r = Reservation::with('property:id,name')->whereIn('property_id', $this->access->allowedIds($request->user()))->findOrFail($filters['r']);
            try {
                $this->messaging->pullOta($r);
            } catch (ChannelError $e) {
                report($e); // sin Channex se ve lo que ya había
            }
            $this->messaging->markRead($r);
            $current = [
                'reservation' => [
                    ...$r->only('id', 'code', 'holder_name', 'holder_email', 'holder_phone', 'status', 'channel', 'adults', 'children'),
                    'arrival' => $r->arrival->toDateString(), 'departure' => $r->departure->toDateString(), 'property' => $r->property->name,
                ],
                'thread' => $this->messaging->thread($r),
                'channels' => $this->messaging->channels($r),
                'wa_templates' => WhatsAppTemplate::where('property_id', $r->property_id)->pluck('kind')->values(),
            ];
        }

        return Inertia::render('Messages', [
            'conversations' => $this->messaging->conversations($ids, (bool) ($filters['sin_leer'] ?? false), $filters['q'] ?? null),
            'current' => $current,
            'filters' => ['sin_leer' => (bool) ($filters['sin_leer'] ?? false), 'q' => $filters['q'] ?? ''],
        ]);
    }

    public function send(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->access->assert($request->user(), $reservation->property_id);
        $data = $request->validate([
            'channel' => ['required', Rule::in(Messaging::CHANNELS)],
            'text' => ['required', 'string', 'max:4000'],
            'subject' => ['nullable', 'string', 'max:190'],
        ]);
        $error = $this->messaging->send($reservation, $data['channel'], trim($data['text']), $request->user()->id, $data['subject'] ?? null);

        return $error ? back()->with('error', $error) : back()->with('success', __('Mensaje enviado.'));
    }

    /** Vuelve a dejar la conversación como no leída. */
    public function unread(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->access->assert($request->user(), $reservation->property_id);
        foreach ([\App\Modules\WhatsApp\Models\WhatsAppMessage::class, \App\Modules\Messaging\Models\ChannelMessage::class, \App\Modules\Mail\Models\MailMessage::class] as $model) {
            $last = $model::where('reservation_id', $reservation->id)->where('direction', 'in')->latest('created_at')->first();
            $last?->forceFill(['read_at' => null])->save();
        }

        return redirect('/mensajes');
    }
}
