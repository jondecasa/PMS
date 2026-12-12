<?php

namespace App\Tenancy;

use App\Tenancy\Encryption\KeyWrapper;
use App\Tenancy\Encryption\Kms\AwsKms;
use App\Tenancy\Encryption\Kms\VaultTransit;
use App\Tenancy\Encryption\KmsKeyWrapper;
use App\Tenancy\Encryption\LocalKeyWrapper;
use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;
use App\Tenancy\Support\TenantCache;
use App\Tenancy\Support\TenantStorage;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(TenantKeyring::class);
        $this->app->singleton(TenantCache::class);
        $this->app->singleton(TenantStorage::class);

        $this->app->singleton(KeyWrapper::class, function ($app) {
            $local = fn () => new LocalKeyWrapper(
                config('tenancy.master_key'),
                (string) config('app.key'),
                $app->isProduction(),
                config('tenancy.previous_master_keys', []),
            );
            // Con un KMS, la clave maestra local solo sirve para abrir lo envuelto antes del cambio.
            $legacy = fn () => config('tenancy.master_key') || ! $app->isProduction() ? $local() : null;
            $kms = config('tenancy.kms');

            return match (config('tenancy.key_wrapper')) {
                'local' => $local(),
                'aws' => new KmsKeyWrapper(new AwsKms(
                    (string) $kms['aws']['region'], (string) $kms['aws']['key_id'], (string) $kms['aws']['access_key'], (string) $kms['aws']['secret_key'],
                    $kms['aws']['session_token'] ?: null, $kms['aws']['endpoint'] ?: null, (int) $kms['timeout'],
                ), $legacy()),
                'vault' => new KmsKeyWrapper(new VaultTransit(
                    (string) $kms['vault']['address'], (string) $kms['vault']['token'], (string) $kms['vault']['key'],
                    (string) $kms['vault']['mount'], $kms['vault']['namespace'] ?: null, (int) $kms['timeout'],
                ), $legacy()),
                default => throw new RuntimeException('Driver de claves no soportado: '.config('tenancy.key_wrapper')),
            };
        });
    }

    public function boot(): void
    {
        // Colas: el cliente viaja con el trabajo (Context del framework) y se
        // restaura en el worker antes de ejecutarlo.
        Context::hydrated(function (ContextRepository $context) {
            $id = $context->get('tenant_id');
            if ($id && ($tenant = Tenant::find($id))) {
                $this->app->make(TenantContext::class)->set($tenant);
            }
        });

        // Antes y después de cada trabajo, el worker olvida el cliente. Con la
        // cola "sync" el trabajo corre dentro de la propia petición: ahí no se
        // olvida, o la petición perdería su cliente (y RLS le ocultaría sus datos).
        $forget = fn () => $this->app->make(TenantContext::class)->forget();
        Queue::looping($forget);
        Queue::after(fn ($e) => $e->connectionName === 'sync' ?: $forget());
        Queue::failing(fn ($e) => $e->connectionName === 'sync' ?: $forget());

        // Si la conexión a PostgreSQL se rehace, se vuelve a fijar el cliente.
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $e) => $this->app->make(TenantContext::class)->reapplyOn($e->connection));
    }
}
