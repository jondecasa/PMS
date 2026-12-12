<?php

namespace App\Models;

use App\Modules\Access\Roles;
use App\Modules\Properties\Models\Property;
use App\Tenancy\Concerns\BelongsToTenant;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Usuario del equipo de un cliente. Pertenece a un único cliente y ve
 * todos sus alojamientos (all_properties) o solo los asignados.
 *
 * @property bool $all_properties
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'all_properties', 'locale'];

    /** Los mismos valores por defecto que la tabla, también en el objeto recién creado. */
    protected $attributes = ['role' => 'recepcion', 'all_properties' => false];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'invitation_hash'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'invited_at' => 'datetime',
            'two_factor_required' => 'boolean',
            'password' => 'hashed',
            'all_properties' => 'boolean',
        ];
    }

    public function properties(): BelongsToMany
    {
        return $this->belongsToMany(Property::class)->withPivot('tenant_id');
    }

    /** Sustituye los alojamientos asignados (el pivote lleva tenant_id para RLS). */
    public function syncProperties(array $propertyIds): void
    {
        $this->properties()->sync(
            collect($propertyIds)->mapWithKeys(fn ($id) => [$id => ['tenant_id' => $this->tenant_id]])->all()
        );
    }

    /** Puede gestionar sociedades, alojamientos y equipo. */
    public function isAdmin(): bool
    {
        return $this->role === 'propietario' && $this->all_properties;
    }

    /** Permiso del rol (ver App\Modules\Access\Roles). */
    public function hasPermission(string $permission): bool
    {
        return $permission === 'settings' ? $this->isAdmin() : Roles::allows($this->role, $permission);
    }

    /** @return array<int, string> */
    public function permissions(): array
    {
        return array_values(array_filter(array_keys(Roles::PERMISSIONS), fn ($p) => $this->hasPermission($p)));
    }
}
