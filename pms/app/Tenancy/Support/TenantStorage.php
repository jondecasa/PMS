<?php

namespace App\Tenancy\Support;

use App\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Ficheros de cliente (escaneos de documentos, facturas en PDF) siempre bajo
 * tenants/{id}/. Rechaza rutas que intenten salir de esa carpeta.
 */
class TenantStorage
{
    public function __construct(private TenantContext $context, private string $disk = 'local') {}

    public function path(string $relative): string
    {
        $relative = ltrim(strtr($relative, ['\\' => '/']), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            throw new InvalidArgumentException("Ruta de fichero no válida: {$relative}");
        }

        return 'tenants/'.$this->context->require('el almacenamiento')->id.'/'.$relative;
    }

    public function put(string $relative, string $contents): string
    {
        $path = $this->path($relative);
        $this->disk()->put($path, $contents);

        return $path;
    }

    public function get(string $relative): ?string
    {
        return $this->disk()->get($this->path($relative));
    }

    public function delete(string $relative): void
    {
        $this->disk()->delete($this->path($relative));
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
