<?php

namespace App\Tenancy\Exceptions;

use RuntimeException;

/** Se intentó leer o escribir datos de cliente sin un cliente activo. Falla cerrado. */
class TenantContextMissing extends RuntimeException
{
    public static function for(string $what): self
    {
        return new self("No hay cliente activo al acceder a {$what}. Usa TenantContext::run() o el middleware 'tenant'.");
    }
}
