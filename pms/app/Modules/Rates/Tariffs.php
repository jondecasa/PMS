<?php

namespace App\Modules\Rates;

/**
 * Tarifas por canal: la base (recepción y reservas directas) y la de cada
 * canal de venta, que va enlazada a la base con un % o lleva precios propios.
 */
final class Tariffs
{
    public const BASE = 'base';

    /** Canales con tarifa propia (código de canal de la reserva => nombre). */
    public const CHANNELS = [
        'web' => 'Motor de reservas',
        'booking' => 'Booking.com',
        'airbnb' => 'Airbnb',
        'expedia' => 'Expedia',
        'other' => 'Otros canales',
    ];

    /** Tarifa que se aplica a una reserva de ese canal (las directas, la base). */
    public static function of(?string $channel): string
    {
        return $channel !== null && isset(self::CHANNELS[$channel]) ? $channel : self::BASE;
    }

    /**
     * Tarifas que van a Channex en un alojamiento: la base y la de cada OTA
     * configurada (el motor de reservas es propio y no pasa por Channex).
     *
     * @return array<int, string>
     */
    public static function forChannelManager(string $propertyId): array
    {
        $configured = Models\ChannelTariff::where('property_id', $propertyId)->where('channel', '!=', 'web')->pluck('channel')->all();

        return [self::BASE, ...array_values(array_intersect(array_keys(self::CHANNELS), $configured))];
    }

    /** @return array<int, string> base y canales */
    public static function all(): array
    {
        return [self::BASE, ...array_keys(self::CHANNELS)];
    }
}
