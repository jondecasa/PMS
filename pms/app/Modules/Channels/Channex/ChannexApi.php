<?php

namespace App\Modules\Channels\Channex;

/**
 * Lo que el PMS usa de Channex. Con CHANNEX_API_KEY se habla con Channex de
 * verdad (ChannexClient); sin ella, en modo simulado (SimulatedChannex), que
 * permite probarlo todo sin cuenta.
 *
 * Revisión de reserva normalizada:
 *   ['id', 'booking_id', 'status' => new|modified|cancelled, 'ota', 'ota_code',
 *    'arrival', 'departure', 'amount', 'currency', 'notes', 'payment_collect', 'locale' => es|en|null,
 *    'customer' => ['name', 'email', 'phone'],
 *    'rooms' => [['room_type_id', 'rate_plan_id', 'arrival', 'departure', 'adults', 'children', 'amount']]]
 */
interface ChannexApi
{
    public function simulated(): bool;

    /** @param  array{title: string, currency: string, timezone: string, city?: ?string, address?: ?string}  $data */
    public function createProperty(array $data): string;

    public function createRoomType(string $propertyId, string $title, int $count, int $adults): string;

    public function createRatePlan(string $propertyId, string $roomTypeId, string $title, int $adults): string;

    /** @param  array<int, array{room_type_id: string, date_from: string, date_to: string, availability: int}>  $values */
    public function pushAvailability(string $propertyId, array $values): void;

    /** @param  array<int, array<string, mixed>>  $values  rate_plan_id, date_from, date_to, rate, min_stay_arrival, closed_to_arrival, closed_to_departure, stop_sell */
    public function pushRestrictions(string $propertyId, array $values): void;

    /** Revisiones de reservas aún sin confirmar (ack). @return array<int, array<string, mixed>> */
    public function bookingFeed(string $propertyId): array;

    public function ack(string $revisionId): void;

    /**
     * Página de Channex para conectar un canal (Channel IFrame), ya autenticada
     * con un token de un solo uso (15 minutos).
     *
     * @param  string  $channelCode  código de Channex: BDC, EXP, ABB…
     */
    public function channelIframeUrl(string $propertyId, string $channelCode, string $username, string $lang): string;

    /**
     * Conexiones con canales de la propiedad.
     *
     * @return array<int, array{id: string, channel: string, title: string, active: bool}>
     */
    public function channels(string $propertyId): array;

    public function deactivateChannel(string $channelId): void;

    /** Actualiza la ficha de la propiedad (dirección, coordenadas, teléfono, descripción, fotos…). */
    public function updateProperty(string $propertyId, array $data): void;

    /**
     * Mensajes con el huésped de una reserva de OTA (Airbnb, Booking.com…), del más antiguo al más reciente.
     *
     * @return array<int, array{id: string, sender: string, body: string, at: string}>  sender: guest | property | system
     */
    public function bookingMessages(string $bookingId): array;

    /**
     * Escribe al huésped por la mensajería de la OTA.
     *
     * @return array{id: string, sender: string, body: string, at: string}
     */
    public function sendBookingMessage(string $bookingId, string $text): array;

    /**
     * Avisos de la API de informes de Booking.com. Channex no los admite en otros
     * canales (responde 422 method_not_supported).
     *
     * @param  string  $report  no_show | invalid_card | cancel_due_invalid_card
     */
    public function reportBooking(string $bookingId, string $report, array $body = []): void;
}
