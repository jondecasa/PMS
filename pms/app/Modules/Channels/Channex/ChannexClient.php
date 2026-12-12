<?php

namespace App\Modules\Channels\Channex;

use App\Modules\Channels\ChannelError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API de Channex (v1). Una sola clave de API (la del PMS como
 * socio de Channex) con acceso a las propiedades de todos los clientes.
 * Documentación: https://docs.channex.io
 */
class ChannexClient implements ChannexApi
{
    public function __construct(private string $apiKey, private string $baseUrl) {}

    public function simulated(): bool
    {
        return false;
    }

    public function createProperty(array $data): string
    {
        return $this->send('post', 'properties', ['property' => array_filter([
            'title' => $data['title'],
            'currency' => $data['currency'],
            'timezone' => $data['timezone'],
            'country' => 'ES',
            'city' => $data['city'] ?? null,
            'address' => $data['address'] ?? null,
            'property_type' => 'hotel',
        ])])['data']['id'];
    }

    public function createRoomType(string $propertyId, string $title, int $count, int $adults): string
    {
        return $this->send('post', 'room_types', ['room_type' => [
            'property_id' => $propertyId,
            'title' => $title,
            'count_of_rooms' => $count,
            'occ_adults' => $adults,
            'occ_children' => 0,
            'occ_infants' => 0,
            'default_occupancy' => $adults,
        ]])['data']['id'];
    }

    public function createRatePlan(string $propertyId, string $roomTypeId, string $title, int $adults): string
    {
        return $this->send('post', 'rate_plans', ['rate_plan' => [
            'property_id' => $propertyId,
            'room_type_id' => $roomTypeId,
            'title' => $title,
            'currency' => 'EUR',
            'sell_mode' => 'per_room',
            'rate_mode' => 'manual',
            'options' => [['occupancy' => $adults, 'is_primary' => true, 'rate' => 0]],
        ]])['data']['id'];
    }

    public function pushAvailability(string $propertyId, array $values): void
    {
        foreach (array_chunk($values, 500) as $chunk) {
            $this->send('post', 'availability', ['values' => array_map(fn ($v) => ['property_id' => $propertyId] + $v, $chunk)]);
        }
    }

    public function pushRestrictions(string $propertyId, array $values): void
    {
        foreach (array_chunk($values, 500) as $chunk) {
            $this->send('post', 'restrictions', ['values' => array_map(fn ($v) => ['property_id' => $propertyId] + $v, $chunk)]);
        }
    }

    public function bookingFeed(string $propertyId): array
    {
        $data = $this->send('get', 'booking_revisions/feed', ['filter' => ['property_id' => $propertyId]])['data'] ?? [];

        return array_map(fn (array $row) => $this->normalize($row), $data);
    }

    public function ack(string $revisionId): void
    {
        $this->send('post', "booking_revisions/{$revisionId}/ack");
    }

    public function channelIframeUrl(string $propertyId, string $channelCode, string $username, string $lang): string
    {
        $token = $this->send('post', 'auth/one_time_token', ['one_time_token' => ['property_id' => $propertyId, 'username' => $username]])['data']['token'];
        // El servidor de la app es el de la API sin /api/v1.
        $server = preg_replace('#/api/v1/?$#', '', rtrim($this->baseUrl, '/'));

        return $server.'/auth/exchange?'.http_build_query([
            'oauth_session_key' => $token,
            'app_mode' => 'headless',
            'redirect_to' => '/channels',
            'property_id' => $propertyId,
            'channels' => $channelCode,
            'lng' => $lang,
        ]);
    }

    public function channels(string $propertyId): array
    {
        $data = $this->send('get', 'channels', ['filter' => ['property_id' => $propertyId], 'pagination' => ['limit' => 100]])['data'] ?? [];

        return array_map(fn (array $row) => [
            'id' => (string) $row['id'],
            'channel' => (string) ($row['attributes']['channel'] ?? ''),
            'title' => (string) ($row['attributes']['title'] ?? ''),
            'active' => (bool) ($row['attributes']['is_active'] ?? false),
        ], $data);
    }

    public function deactivateChannel(string $channelId): void
    {
        $this->send('post', "channels/{$channelId}/deactivate");
    }

    public function updateProperty(string $propertyId, array $data): void
    {
        $this->send('put', "properties/{$propertyId}", ['property' => $data]);
    }

    public function bookingMessages(string $bookingId): array
    {
        $data = $this->send('get', "bookings/{$bookingId}/messages", ['pagination' => ['limit' => 100], 'order' => ['inserted_at' => 'asc']])['data'] ?? [];
        $rows = array_map(fn (array $row) => $this->message($row), $data);
        usort($rows, fn ($a, $b) => strcmp($a['at'], $b['at']));

        return $rows;
    }

    public function sendBookingMessage(string $bookingId, string $text): array
    {
        return $this->message($this->send('post', "bookings/{$bookingId}/messages", ['message' => ['message' => $text]])['data'] ?? []);
    }

    public function reportBooking(string $bookingId, string $report, array $body = []): void
    {
        $this->send('post', "bookings/{$bookingId}/{$report}", $body);
    }

    private function message(array $row): array
    {
        $a = $row['attributes'] ?? [];

        return [
            'id' => (string) ($row['id'] ?? $a['id'] ?? ''),
            'sender' => (string) ($a['sender'] ?? 'guest'),
            'body' => (string) ($a['message'] ?? ''),
            'at' => (string) ($a['inserted_at'] ?? $a['created_at'] ?? now()->toIso8601String()),
        ];
    }

    /** Revisión de Channex → formato del PMS (ver ChannexApi). */
    private function normalize(array $row): array
    {
        $a = $row['attributes'] ?? [];
        $c = $a['customer'] ?? [];

        return [
            'id' => (string) ($row['id'] ?? $a['id']),
            'booking_id' => (string) $a['booking_id'],
            'status' => (string) $a['status'],
            'ota' => (string) ($a['ota_name'] ?? ''),
            'ota_code' => $a['ota_reservation_code'] ?? null,
            'arrival' => $a['arrival_date'],
            'departure' => $a['departure_date'],
            'amount' => (string) ($a['amount'] ?? '0'),
            'currency' => $a['currency'] ?? 'EUR',
            'notes' => $a['notes'] ?? null,
            'payment_collect' => $a['payment_collect'] ?? null,
            // Idioma de los emails: el del huésped si lo trae; si no, por su país (fuera de España, inglés).
            'locale' => $this->locale($c['language'] ?? null, $c['country'] ?? null),
            'customer' => [
                'name' => trim(($c['name'] ?? '').' '.($c['surname'] ?? '')),
                'email' => $c['mail'] ?? null,
                'phone' => $c['phone'] ?? null,
            ],
            'rooms' => array_map(fn (array $r) => [
                'room_type_id' => $r['room_type_id'] ?? null,
                'rate_plan_id' => $r['rate_plan_id'] ?? null,
                'arrival' => $r['checkin_date'] ?? $a['arrival_date'],
                'departure' => $r['checkout_date'] ?? $a['departure_date'],
                'adults' => (int) ($r['occupancy']['adults'] ?? 2),
                'children' => (int) ($r['occupancy']['children'] ?? 0) + (int) ($r['occupancy']['infants'] ?? 0),
                'amount' => (string) ($r['amount'] ?? '0'),
            ], $a['rooms'] ?? []),
        ];
    }

    private function locale(?string $language, ?string $country): ?string
    {
        if ($language) {
            return str_starts_with(strtolower($language), 'es') ? 'es' : 'en';
        }

        return $country ? (strtoupper($country) === 'ES' ? 'es' : 'en') : null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withHeaders(['user-api-key' => $this->apiKey])
            ->acceptJson()->asJson()->timeout(20)->retry(2, 500, throw: false);
    }

    private function send(string $method, string $path, array $body = []): array
    {
        try {
            /** @var Response $res */
            $res = $this->http()->{$method}($path, $body);
        } catch (ConnectionException $e) {
            throw new ChannelError(__('No se pudo conectar con Channex: :error', ['error' => $e->getMessage()]), 0, $e);
        }
        if ($res->failed()) {
            $errors = $res->json('errors');
            $detail = is_array($errors) ? json_encode($errors, JSON_UNESCAPED_UNICODE) : $res->body();
            throw new ChannelError(__('Channex respondió :status: :detail', ['status' => $res->status(), 'detail' => mb_substr((string) $detail, 0, 400)]));
        }

        return $res->json() ?? [];
    }
}
