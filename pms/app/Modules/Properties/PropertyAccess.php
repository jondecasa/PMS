<?php

namespace App\Modules\Properties;

use App\Models\User;
use App\Modules\Properties\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Qué alojamientos puede ver cada usuario y cuál tiene seleccionado.
 *
 * Esto es separación por permisos DENTRO de un cliente (hotel y apartamentos
 * del mismo dueño). El aislamiento entre clientes distintos lo dan las
 * barreras de tenancy (scopes, claves compuestas, RLS y cifrado).
 */
class PropertyAccess
{
    public const SESSION_KEY = 'property';

    /** @var array<int, Collection<int, Property>> */
    private array $cache = [];

    /** @return Collection<int, Property> */
    public function allowed(User $user): Collection
    {
        return $this->cache[$user->id] ??= ($user->all_properties
            ? Property::query()
            : $user->properties()->getQuery()
        )->orderBy('properties.name')->get(['properties.id', 'properties.name', 'properties.type', 'properties.legal_entity_id']);
    }

    /** @return array<int, string> */
    public function allowedIds(User $user): array
    {
        return $this->allowed($user)->pluck('id')->all();
    }

    public function can(User $user, ?string $propertyId): bool
    {
        return $propertyId !== null && in_array($propertyId, $this->allowedIds($user), true);
    }

    /** Fuera de sus alojamientos, el recurso "no existe" (404): no se revela nada. */
    public function assert(User $user, ?string $propertyId): void
    {
        abort_unless($this->can($user, $propertyId), 404);
    }

    /** Alojamiento seleccionado; null = todos los que puede ver. */
    public function selected(Request $request): ?string
    {
        $user = $request->user();
        $value = $request->session()->get(self::SESSION_KEY);
        if ($value && $this->can($user, $value)) {
            return $value;
        }
        $ids = $this->allowedIds($user);

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** Alojamientos que entran en las pantallas ahora mismo. @return array<int, string> */
    public function scopeIds(Request $request): array
    {
        $selected = $this->selected($request);

        return $selected ? [$selected] : $this->allowedIds($request->user());
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
