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
}
