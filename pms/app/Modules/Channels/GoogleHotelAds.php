<?php

namespace App\Modules\Channels;

use App\Modules\BookingEngine\BookingDesign;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitPhoto;
use App\Modules\Rates\Models\RatePlan;

/**
 * Google Hotel Ads y enlaces de reserva gratuitos, a través de Channex
 * (canal «Google Hotel Search», código GHA). Google compara el alojamiento
 * por nombre, dirección y teléfono, y exige ubicación, fotos, descripción y
 * políticas: aquí se comprueba antes de conectar y se mandan a Channex.
 *
 * Cuando alguien reserva desde Google llega al motor de reservas propio con
 * las fechas ya puestas (enlace de reserva con los marcadores de Channex) y la
 * reserva se marca con origen «Google».
 */
class GoogleHotelAds
{
    /** Valor de ?src= en el enlace de reserva y de channel_ref en la reserva. */
    public const SOURCE = 'google';

    public const REF = 'Google';

    /**
     * Lo que pide Google, con si está y dónde se arregla.
     *
     * @return array<int, array{key: string, label: string, ok: bool, where: string}>
     */
    public function checklist(Property $p): array
    {
        $design = app(BookingDesign::class)->of($p);
        $photos = UnitPhoto::whereIn('unit_id', $p->units()->select('id'))->count() + ($design['hero'] ? 1 : 0);

        return [
            ['key' => 'address', 'label' => __('Dirección, localidad y código postal'), 'ok' => filled($p->address) && filled($p->city) && filled($p->postal_code), 'where' => 'alojamientos'],
            ['key' => 'location', 'label' => __('Ubicación en el mapa (coordenadas)'), 'ok' => $p->latitude !== null && $p->longitude !== null, 'where' => 'alojamientos'],
            ['key' => 'description', 'label' => __('Descripción del alojamiento'), 'ok' => mb_strlen(trim((string) $p->description)) >= 50, 'where' => 'alojamientos'],
            ['key' => 'phone', 'label' => __('Teléfono de contacto'), 'ok' => filled($design['phone']), 'where' => 'web'],
            ['key' => 'photos', 'label' => __('Fotos del alojamiento'), 'ok' => $photos >= 1, 'where' => 'alojamientos'],
            ['key' => 'booking', 'label' => __('Motor de reservas activo (a él llegan las reservas desde Google)'), 'ok' => (bool) $p->booking_enabled && filled($p->booking_slug), 'where' => 'web'],
            ['key' => 'policy', 'label' => __('Condiciones de la reserva y política de cancelación'), 'ok' => filled($p->booking_terms) && RatePlan::where('property_id', $p->id)->where('active', true)->exists(), 'where' => 'web'],
        ];
    }

    public function ready(Property $p): bool
    {
        return collect($this->checklist($p))->every(fn ($c) => $c['ok']);
    }

    /**
     * Enlace de reserva para Google: el motor propio con las fechas y los
     * adultos que el viajero eligió en Google (marcadores de Channex).
     */
    public function bookingLink(Property $p): ?string
    {
        if (! $p->booking_slug) {
            return null;
        }

        return url($p->bookingPath()).'?arrival=(CHECKIN_DATE)&departure=(CHECKOUT_DATE)&adults=(ADULTS)&src='.self::SOURCE;
    }

    /** Datos de la ficha que se mandan a Channex (y de ahí a Google). */
    public function content(Property $p): array
    {
        $design = app(BookingDesign::class)->of($p);
        $urls = UnitPhoto::whereIn('unit_id', $p->units()->select('id'))->orderBy('sort')->limit(30)->pluck('id')->map(fn ($id) => url('/photos/'.$id));
        $hero = app(BookingDesign::class)->public($p)['hero'];
        $photos = collect($hero ? [url($hero)] : [])->concat($urls)->values()->map(fn ($u, $i) => ['url' => $u, 'position' => $i])->all();

        return array_filter([
            'title' => $p->name,
            'address' => $p->address,
            'city' => $p->city,
            'state' => $p->province,
            'zip_code' => $p->postal_code,
            'country' => $p->country ?: 'ES',
            'latitude' => $p->latitude !== null ? (string) $p->latitude : null,
            'longitude' => $p->longitude !== null ? (string) $p->longitude : null,
            'timezone' => $p->timezone ?: config('app.timezone'),
            'phone' => $design['phone'],
            'email' => $design['email'] ?: $p->reply_to,
            'website' => $design['website'] ?: ($p->booking_slug ? url($p->bookingPath()) : null),
            'content' => array_filter(['description' => $p->description, 'photos' => $photos]),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
