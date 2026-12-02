<?php

namespace App\Tenancy\Support;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Cache\Repository;

/**
 * Caché con la clave prefijada por el cliente activo. Usar siempre esta
 * clase para datos de cliente; Cache:: directo solo para datos globales.
 */
class TenantCache
{
    public function __construct(private Repository $cache, private TenantContext $context) {}

    public function key(string $key): string
    {
        return 't:'.$this->context->require('la caché')->id.':'.$key;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($this->key($key), $default);
    }

    public function put(string $key, mixed $value, \DateTimeInterface|\DateInterval|int|null $ttl = null): bool
    {
        return $this->cache->put($this->key($key), $value, $ttl);
    }

    public function remember(string $key, \DateTimeInterface|\DateInterval|int|null $ttl, Closure $callback): mixed
    {
        return $this->cache->remember($this->key($key), $ttl, $callback);
    }

    public function forget(string $key): bool
    {
        return $this->cache->forget($this->key($key));
    }
}
