<?php

namespace App\Tenancy\Concerns;

use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Para todo modelo con datos de un cliente.
 *
 *  - Lecturas: solo ve filas del cliente activo (y RLS lo repite en PostgreSQL).
 *  - Altas: rellena tenant_id con el cliente activo; no admite otro.
 *  - Cambios y borrados: bloquea si la fila es de otro cliente.
 *  - Sin cliente activo: excepción. Para tareas de plataforma, withoutTenancy().
 *
 * @property string $tenant_id
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model) {
            $active = app(TenantContext::class)->require($model::class)->id;
            if ($model->tenant_id && $model->tenant_id !== $active) {
                throw CrossTenantAccess::for($model::class, $model->tenant_id, $active);
            }
            $model->tenant_id = $active;
        });

        $guard = function (Model $model) {
            $active = app(TenantContext::class)->require($model::class)->id;
            $owner = $model->getOriginal('tenant_id') ?? $model->tenant_id;
            if ($owner !== $active || $model->tenant_id !== $active) {
                throw CrossTenantAccess::for($model::class, $owner, $active);
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Consulta sin filtro de cliente. Solo para procesos de plataforma auditados. */
    public static function withoutTenancy(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }
}
