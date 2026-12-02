<?php

namespace App\Tenancy\Concerns;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Filtra toda consulta por el cliente activo. Sin cliente activo, lanza excepción. */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenant = app(TenantContext::class)->require($model::class);

        $builder->where($model->qualifyColumn('tenant_id'), $tenant->id);
    }
}
