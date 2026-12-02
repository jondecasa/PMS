<?php

namespace App\Tenancy\Exceptions;

use RuntimeException;

/** Un registro de un cliente se intentó usar con otro cliente activo. */
class CrossTenantAccess extends RuntimeException
{
    public static function for(string $model, ?string $owner, ?string $active): self
    {
        return new self("Acceso cruzado bloqueado en {$model}: pertenece a {$owner} y el cliente activo es {$active}.");
    }
}
