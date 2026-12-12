<?php

namespace App\Modules\Channels\Channex;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Channex simulado (sin CHANNEX_API_KEY): crea ids falsos, acepta los envíos
 * sin mandarlos a ningún sitio y guarda en caché una cola de reservas de
 * prueba que se generan desde Configuración → Canales.
 */
class SimulatedChannex implements ChannexApi
{
    public function simulated(): bool
    {
        return true;
    }

    public function createProperty(array $data): string
    {
        return 'sim-'.Str::uuid();
    }

    public function createRoomType(string $propertyId, string $title, int $count, int $adults): string
    {
        return 'sim-'.Str::uuid();
    }

    public function createRatePlan(string $propertyId, string $roomTypeId, string $title, int $adults): string
    {
        return 'sim-'.Str::uuid();
    }

    public function pushAvailability(string $propertyId, array $values): void
    {
        $this->remember($propertyId, 'availability', $values);
    }

    public function pushRestrictions(string $propertyId, array $values): void
    {
        $this->remember($propertyId, 'restrictions', $values);
    }

    public function bookingFeed(string $propertyId): array
    {
        return array_values(Cache::get($this->key($propertyId), []));
    }

    public function ack(string $revisionId): void
    {
        $owner = Cache::pull("channex-sim:rev:{$revisionId}");
        if ($owner) {
            $feed = Cache::get($this->key($owner), []);
            unset($feed[$revisionId]);
            Cache::forever($this->key($owner), $feed);
        }
    }

    /** Sin Channex no hay página de conexión: el canal se da de alta con su id en la OTA. */
    public function channelIframeUrl(string $propertyId, string $channelCode, string $username, string $lang): string
    {
        throw new \App\Modules\Channels\ChannelError(__('En modo simulado no hay página de Channex: indica el id del alojamiento en el canal.'));
    }

    public function channels(string $propertyId): array
    {
        return [];
    }

    public function deactivateChannel(string $channelId): void {}

    public function updateProperty(string $propertyId, array $data): void
    {
        $this->remember($propertyId, 'property', $data);
    }

    public function bookingMessages(string $bookingId): array
    {
        return array_values(Cache::get("channex-sim:msgs:{$bookingId}", []));
    }

    public function sendBookingMessage(string $bookingId, string $text): array
    {
        return $this->addMessage($bookingId, 'property', $text);
    }

    /** Un mensaje en la conversación de una reserva, como si lo escribiese el huésped en la OTA (demo y pruebas). */
    public function addMessage(string $bookingId, string $sender, string $text, ?string $at = null): array
    {
        $msg = ['id' => 'sim-msg-'.Str::uuid(), 'sender' => $sender, 'body' => $text, 'at' => $at ?? now()->toIso8601String()];
        $all = Cache::get("channex-sim:msgs:{$bookingId}", []);
        $all[] = $msg;
        Cache::forever("channex-sim:msgs:{$bookingId}", $all);

        return $msg;
    }

    /** Guarda el aviso; las pruebas lo leen con reports(). */
    public function reportBooking(string $bookingId, string $report, array $body = []): void
    {
        $all = Cache::get("channex-sim:reports:{$bookingId}", []);
        $all[] = ['report' => $report, 'body' => $body];
        Cache::forever("channex-sim:reports:{$bookingId}", $all);
    }

    /** @return array<int, array{report: string, body: array}> */
    public function reports(string $bookingId): array
    {
        return Cache::get("channex-sim:reports:{$bookingId}", []);
    }

    /** Pone una revisión en la cola, como si llegase de una OTA. Devuelve su id. */
    public function enqueue(string $propertyId, array $revision): string
    {
        $revision['id'] ??= 'sim-rev-'.Str::uuid();
        $feed = Cache::get($this->key($propertyId), []);
        $feed[$revision['id']] = $revision;
        Cache::forever($this->key($propertyId), $feed);
        Cache::forever("channex-sim:rev:{$revision['id']}", $propertyId);

        return $revision['id'];
    }

    /** Último envío de cada tipo (para las pruebas). */
    public function last(string $propertyId, string $kind): array
    {
        return Cache::get("channex-sim:{$propertyId}:{$kind}", []);
    }

    private function remember(string $propertyId, string $kind, array $values): void
    {
        Cache::forever("channex-sim:{$propertyId}:{$kind}", $values);
    }

    private function key(string $propertyId): string
    {
        return "channex-sim:feed:{$propertyId}";
    }
}
