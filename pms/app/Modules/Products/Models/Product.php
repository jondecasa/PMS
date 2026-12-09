<?php

namespace App\Modules\Products\Models;

use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Producto o extra del catálogo de un alojamiento. El precio es con IVA; el
 * IVA lo marca la categoría de cargo. Al cargarlo en una ficha se copian el
 * nombre y el precio: cambiar el catálogo no toca lo ya cargado.
 *
 * @property string $price
 * @property string $pricing  unit | night | person_night
 */
class Product extends Model
{
    use BelongsToTenant, HasUuids;

    /** Cómo se cuenta la cantidad al cargarlo en una reserva. */
    /** Comida que es (cuenta en el informe de régimen). */
    public const MEALS = [
        'breakfast' => 'Desayuno',
        'lunch' => 'Comida',
        'dinner' => 'Cena',
    ];

    public const PRICING = [
        'unit' => 'Por unidad',
        'night' => 'Por noche',
        'person_night' => 'Por persona y noche',
    ];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['price' => 'decimal:2', 'active' => 'boolean', 'online' => 'boolean', 'sort' => 'integer', 'upsell' => 'boolean', 'max_quantity' => 'integer'];

    /** Lado mayor de la foto del producto (px). */
    public const IMAGE_SIZE = 900;

    /** Dirección pública de la foto (el nombre cambia con cada foto: caché larga). */
    public function imageUrl(): ?string
    {
        return $this->image ? "/producto-foto/{$this->id}/{$this->image}" : null;
    }

    public function imagePath(): ?string
    {
        return $this->image ? "booking/{$this->property_id}/{$this->image}" : null;
    }

    /**
     * Cantidad en una reserva del motor: los de por unidad, la que elige el
     * huésped (de 1 al máximo); los demás, por noches o personas.
     */
    public function quantityForBooking(Reservation $r, ?int $chosen): int
    {
        return $this->pricing === 'unit' && $chosen !== null
            ? max(1, min(max(1, (int) $this->max_quantity), $chosen))
            : $this->quantityForReservation($r);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }

    /** Cantidad que corresponde en una estancia: 1, las noches o las noches por persona. */
    public function quantityFor(int $nights, int $guests): int
    {
        return match ($this->pricing) {
            'night' => max(1, $nights),
            'person_night' => max(1, $nights) * max(1, $guests),
            default => 1,
        };
    }

    public function quantityForReservation(Reservation $r): int
    {
        return $this->quantityFor($r->nights(), (int) $r->adults + (int) $r->children);
    }

    public function vatRate(): int
    {
        return Charge::CATEGORIES[$this->category]['vat'] ?? 21;
    }

    /** @return array<string, mixed> */
    public function toPublic(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'category' => $this->category,
            'price' => (string) $this->price, 'pricing' => $this->pricing, 'active' => $this->active, 'online' => $this->online,
            'vat_rate' => $this->vatRate(), 'meal' => $this->meal,
            'upsell' => (bool) $this->upsell, 'image' => $this->imageUrl(), 'max_quantity' => max(1, (int) $this->max_quantity),
        ];
    }
}
