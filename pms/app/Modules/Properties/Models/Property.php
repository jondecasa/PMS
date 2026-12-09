<?php

namespace App\Modules\Properties\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un alojamiento (establecimiento): su código de SES.Hospedajes, tasa
 * turística, unidades y planning. Pertenece a una sociedad fiscal.
 */
class Property extends Model
{
    use BelongsToTenant, HasUuids;

    public const TYPES = [
        'hotel' => 'Hotel',
        'apartamentos' => 'Apartamentos',
        'rural' => 'Casa rural',
        'hostal' => 'Hostal',
        'albergue' => 'Albergue',
        'camping' => 'Camping',
    ];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['auto_inspect_stayovers' => 'boolean', 'faucets_idle_days' => 'integer', 'auto_inspect_last_run' => 'date', 'weekend_percent' => 'decimal:2', 'booking_enabled' => 'boolean', 'booking_deposit_percent' => 'integer', 'booking_design' => 'array', 'latitude' => 'decimal:6', 'longitude' => 'decimal:6', 'require_cash_shift' => 'boolean', 'tourist_tax' => 'array', 'ine_survey' => 'array'];

    protected static function booted(): void
    {
        // Dirección de su motor de reservas: /booking-{slug}.
        static::creating(function (Property $p) {
            $p->booking_slug ??= self::uniqueBookingSlug($p->name, $p->tenant_id);
        });
    }

    /** Slug libre en la cuenta a partir del nombre (apartamentos-el-pajar, -2, -3…). */
    public static function uniqueBookingSlug(string $name, ?string $tenantId, ?string $ignoreId = null): string
    {
        $base = \Illuminate\Support\Str::slug($name) ?: 'alojamiento';
        $taken = fn (string $s) => \Illuminate\Support\Facades\DB::table('properties')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('booking_slug', $s)->exists();
        $slug = $base;
        for ($i = 2; $taken($slug); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    public function bookingPath(): string
    {
        return '/booking-'.$this->booking_slug;
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class)->orderBy('sort');
    }

    /** Usuarios con acceso explícito (además de los que ven todos los alojamientos). */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('tenant_id');
    }
}
