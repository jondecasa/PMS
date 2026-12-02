<?php

namespace Tests\Feature\Tenancy;

use App\Tenancy\Exceptions\TenantContextMissing;
use App\Tenancy\Support\TenantCache;
use App\Tenancy\Support\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/** Barrera 3: caché, ficheros y colas llevan siempre el cliente. */
class InfrastructureIsolationTest extends TestCase
{
    public function test_la_cache_separa_claves_por_cliente(): void
    {
        $a = $this->makeTenant('a');
        $b = $this->makeTenant('b');
        $cache = app(TenantCache::class);

        $this->ctx()->run($a, fn () => $cache->put('ocupacion', 70));
        $this->ctx()->run($b, fn () => $cache->put('ocupacion', 20));

        $this->assertSame(70, $this->ctx()->run($a, fn () => $cache->get('ocupacion')));
        $this->assertSame(20, $this->ctx()->run($b, fn () => $cache->get('ocupacion')));
    }

    public function test_la_cache_de_cliente_exige_cliente_activo(): void
    {
        $this->expectException(TenantContextMissing::class);
        app(TenantCache::class)->get('ocupacion');
    }

    public function test_los_ficheros_van_a_la_carpeta_del_cliente(): void
    {
        Storage::fake('local');
        $a = $this->makeTenant('a');

        $path = $this->ctx()->run($a, fn () => app(TenantStorage::class)->put('documentos/dni.jpg', 'imagen'));

        $this->assertSame("tenants/{$a->id}/documentos/dni.jpg", $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_no_se_puede_salir_de_la_carpeta_del_cliente(): void
    {
        $a = $this->makeTenant('a');

        $this->expectException(InvalidArgumentException::class);
        $this->ctx()->run($a, fn () => app(TenantStorage::class)->path('../otro-cliente/dni.jpg'));
    }

    public function test_un_trabajo_en_cola_se_ejecuta_con_el_cliente_que_lo_encolo(): void
    {
        config(['queue.default' => 'database']);
        $a = $this->makeTenant('a');
        $b = $this->makeTenant('b');

        $this->ctx()->run($a, function () { RecordTenantJob::dispatch('primero'); });
        $this->ctx()->run($b, function () { RecordTenantJob::dispatch('segundo'); });
        $this->assertFalse($this->ctx()->check());

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

        $this->assertSame($a->id, Cache::get('job:primero'));
        $this->assertSame($b->id, Cache::get('job:segundo'));
    }

    public function test_con_cola_sync_la_peticion_conserva_su_cliente_tras_el_trabajo(): void
    {
        config(['queue.default' => 'sync']);
        $a = $this->makeTenant('a');

        $this->ctx()->run($a, function () use ($a) {
            RecordTenantJob::dispatch('sync');
            $this->assertSame($a->id, $this->ctx()->id());
        });
        $this->assertSame($a->id, Cache::get('job:sync'));
    }

    public function test_un_trabajo_encolado_sin_cliente_no_hereda_el_del_trabajo_anterior(): void
    {
        config(['queue.default' => 'database']);
        $a = $this->makeTenant('a');

        $this->ctx()->run($a, function () { RecordTenantJob::dispatch('con-cliente'); });
        RecordTenantJob::dispatch('sin-cliente');

        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true]);

        $this->assertSame($a->id, Cache::get('job:con-cliente'));
        $this->assertSame('ninguno', Cache::get('job:sin-cliente'));
    }
}

class RecordTenantJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public string $label) {}

    public function handle(TenantContext $context): void
    {
        Cache::put("job:{$this->label}", $context->id() ?? 'ninguno');
    }
}
