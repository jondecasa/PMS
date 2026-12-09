<?php

namespace App\Modules\Channels;

use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\SalesChannel;
use App\Modules\Properties\Models\Property;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Canales de venta: Booking.com, Expedia, Airbnb… conectados desde el propio
 * PMS. Por debajo va Channex: al conectar el primero se da de alta el
 * alojamiento en Channex (tipologías y tarifas) y después se abre su página
 * de conexión del canal (Channel IFrame), donde se introduce el id del
 * alojamiento en la OTA y se asocian habitaciones y tarifas. Desde ese momento
 * las reservas del canal entran solas y le llegan precios y disponibilidad.
 */
class SalesChannels
{
    /**
     * Canales que se ofrecen. channex: código de Channex; tariff/reservation:
     * con qué tarifa se vende y qué canal llevan sus reservas en el PMS.
     */
    public const LIST = [
        'booking' => ['label' => 'Booking.com', 'channex' => 'BDC', 'match' => ['booking', 'bdc'], 'tariff' => 'booking', 'id_label' => 'Hotel ID'],
        'expedia' => ['label' => 'Expedia', 'channex' => 'EXP', 'match' => ['expedia', 'exp'], 'tariff' => 'expedia', 'id_label' => 'Hotel ID'],
        'airbnb' => ['label' => 'Airbnb', 'channex' => 'ABB', 'match' => ['airbnb', 'abb'], 'tariff' => 'airbnb', 'id_label' => 'Listing ID'],
        'agoda' => ['label' => 'Agoda', 'channex' => 'AGO', 'match' => ['agoda', 'ago'], 'tariff' => 'other', 'id_label' => 'Property ID'],
        'vrbo' => ['label' => 'Vrbo', 'channex' => 'VRB', 'match' => ['vrbo', 'homeaway', 'vrb'], 'tariff' => 'other', 'id_label' => 'Property ID'],
        // Enlaces de reserva gratuitos y anuncios en Google: las reservas llegan al motor propio.
        'google' => ['label' => 'Google Hotel Ads', 'channex' => 'GHA', 'match' => ['google', 'gha'], 'tariff' => 'other', 'id_label' => 'Hotel Center ID'],
    ];

    public function __construct(private ChannelManager $manager) {}

    public function simulated(): bool
    {
        return $this->manager->api()->simulated();
    }

    /** Conexión con Channex del alojamiento; la crea (con su estructura) si aún no la tiene. */
    public function ensureConnection(Property $p): ChannelConnection
    {
        $conn = ChannelConnection::where('property_id', $p->id)->first();
        if ($conn) {
            return $conn;
        }
        $conn = $this->manager->connect($p);
        $this->manager->pushPending($conn);

        return $conn;
    }

    /** URL de la página de Channex para conectar el canal (solo con Channex de verdad). */
    public function connectUrl(Property $p, string $code, string $username, string $lang): string
    {
        $conn = $this->ensureConnection($p);
        $this->beforeConnect($p, $code, $conn);

        return $this->manager->api()->channelIframeUrl($conn->channex_property_id, self::LIST[$code]['channex'], $username, $lang);
    }

    /** Modo simulado: el canal queda conectado con el id del alojamiento en la OTA. */
    public function connectSimulated(Property $p, string $code, string $externalId): SalesChannel
    {
        $this->beforeConnect($p, $code, $this->ensureConnection($p));

        return SalesChannel::updateOrCreate(['property_id' => $p->id, 'code' => $code], [
            'external_id' => $externalId, 'title' => self::LIST[$code]['label'].' · '.$externalId,
            'channex_channel_id' => 'sim-'.$code, 'active' => true, 'connected_at' => now(),
        ]);
    }

    /** Google comprueba la ficha del alojamiento: tiene que estar completa y se manda antes a Channex. */
    private function beforeConnect(Property $p, string $code, ChannelConnection $conn): void
    {
        if ($code !== 'google') {
            return;
        }
        $google = app(GoogleHotelAds::class);
        $missing = collect($google->checklist($p))->reject(fn ($c) => $c['ok'])->pluck('label');
        if ($missing->isNotEmpty()) {
            throw new ChannelError(__('Para Google falta: :missing.', ['missing' => mb_strtolower($missing->implode(', '))]));
        }
        $this->manager->api()->updateProperty($conn->channex_property_id, $google->content($p));
    }

    /**
     * Trae de Channex las conexiones de la propiedad y deja la tabla igual.
     * Devuelve cuántos canales quedan activos.
     */
    public function refresh(Property $p): int
    {
        $conn = ChannelConnection::where('property_id', $p->id)->first();
        if (! $conn || $this->simulated()) {
            return SalesChannel::where('property_id', $p->id)->where('active', true)->count();
        }

        $remote = collect($this->manager->api()->channels($conn->channex_property_id))
            ->map(fn (array $c) => $c + ['code' => self::codeOf($c['channel'].' '.$c['title'])])
            ->filter(fn (array $c) => $c['code'] !== null)
            // Si hay varias conexiones del mismo canal, manda la activa.
            ->sortByDesc('active')->unique('code');

        DB::transaction(function () use ($p, $remote) {
            SalesChannel::where('property_id', $p->id)->whereNotIn('code', $remote->pluck('code'))->delete();
            foreach ($remote as $c) {
                $row = SalesChannel::firstOrNew(['property_id' => $p->id, 'code' => $c['code']]);
                $row->fill(['channex_channel_id' => $c['id'], 'title' => mb_substr($c['title'], 0, 120), 'active' => $c['active']]);
                $row->connected_at ??= now();
                $row->save();
            }
        });

        return $remote->where('active', true)->count();
    }

    /** Desconecta el canal: deja de recibir precios y reservas. */
    public function disconnect(Property $p, string $code): void
    {
        $row = SalesChannel::where('property_id', $p->id)->where('code', $code)->firstOrFail();
        if ($this->simulated()) {
            $row->delete();

            return;
        }
        $this->manager->api()->deactivateChannel($row->channex_channel_id);
        $row->forceFill(['active' => false])->save();
    }

    /** Código del PMS a partir del canal o el nombre que da Channex («BookingCom», «Booking.com»…). */
    public static function codeOf(string $channel): ?string
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($channel), -1, PREG_SPLIT_NO_EMPTY);
        $flat = implode('', $words);
        foreach (self::LIST as $code => $c) {
            foreach ($c['match'] as $m) {
                if (strlen($m) <= 3 ? in_array($m, $words, true) : str_contains($flat, $m)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /** Estado de cada canal para la pantalla. */
    public function summary(Property $p): array
    {
        $rows = SalesChannel::where('property_id', $p->id)->get()->keyBy('code');
        $tariffs = ChannelTariff::where('property_id', $p->id)->get()->keyBy('channel');
        $since = today()->subYear()->toDateString();
        $google = Reservation::where('property_id', $p->id)->where('channel', 'web')->where('channel_ref', GoogleHotelAds::REF)
            ->whereNotIn('status', [Reservation::CANCELLED, Reservation::NO_SHOW])->where('arrival', '>=', today()->subYear()->toDateString())
            ->selectRaw('count(*) as n, coalesce(sum(total), 0) as revenue, sum(case when arrival >= ? then 1 else 0 end) as upcoming', [today()->toDateString()])->first();
        $stats = Reservation::where('property_id', $p->id)->whereIn('channel', ['booking', 'expedia', 'airbnb'])
            ->whereNotIn('status', [Reservation::CANCELLED, Reservation::NO_SHOW])
            ->where('arrival', '>=', $since)
            ->selectRaw('channel, count(*) as n, coalesce(sum(total), 0) as revenue, sum(case when arrival >= ? then 1 else 0 end) as upcoming', [today()->toDateString()])
            ->groupBy('channel')->get()->keyBy('channel');

        return collect(self::LIST)->map(function (array $c, string $code) use ($rows, $tariffs, $stats, $google, $p) {
            $row = $rows->get($code);
            $tariff = $c['tariff'] !== 'other' ? $tariffs->get($c['tariff']) : null;
            $s = $code === 'google' ? $google : ($c['tariff'] !== 'other' ? $stats->get($code) : null);

            return [
                'code' => $code,
                'label' => $c['label'],
                'id_label' => $c['id_label'],
                'status' => $row ? ($row->active ? 'active' : 'inactive') : 'none',
                'title' => $row?->title,
                'external_id' => $row?->external_id,
                'connected_at' => $row?->connected_at?->toIso8601String(),
                'tariff' => $tariff ? ['percent' => (string) $tariff->percent, 'own_prices' => $tariff->own_prices, 'commission' => (string) $tariff->commission_percent] : null,
                'google' => $code === 'google' ? [
                    'checklist' => app(GoogleHotelAds::class)->checklist($p),
                    'booking_link' => app(GoogleHotelAds::class)->bookingLink($p),
                ] : null,
                'stats' => $c['tariff'] !== 'other' || $code === 'google' ? ['reservations' => (int) ($s->n ?? 0), 'revenue' => number_format((float) ($s->revenue ?? 0), 2, '.', ''), 'upcoming' => (int) ($s->upcoming ?? 0)] : null,
            ];
        })->values()->all();
    }
}
