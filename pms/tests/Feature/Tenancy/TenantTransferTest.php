<?php

namespace Tests\Feature\Tenancy;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Models\User;
use App\Modules\Customers\Models\Customer;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Encryption\KeyWrapper;
use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;
use App\Tenancy\Support\TenantStorage;
use App\Tenancy\Transfer\Bundle;
use App\Tenancy\Transfer\TenantSchema;
use App\Tenancy\Transfer\TenantTransfer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Traslado de un cliente entre celdas: exportar, borrar, importar con otra
 * clave maestra y otra APP_KEY (como en otra celda) y comprobar que todo
 * vuelve igual; fichero manipulado; cambio de ruta en el directorio.
 */
class TenantTransferTest extends TestCase
{
    private array $a;

    private array $b;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->a = $this->makeTenantWithData('a');
        $this->b = $this->makeTenantWithData('b');
        $this->file = tempnam(sys_get_temp_dir(), 'kaku');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function as(Tenant $t, callable $fn): mixed
    {
        return $this->ctx()->run($t, $fn);
    }

    /** Datos variados del cliente a: cifrados, ciclo reserva ↔ factura, usuarios que se referencian, token, fichero grande. */
    private function seedA(): array
    {
        $tenant = $this->a['tenant'];
        $this->actingAs($this->a['user'])->post("http://a.pms.test/reservations/{$this->a['reservation']->id}/invoice", ['type' => 'F2'])->assertSessionHas('invoice');

        return $this->as($tenant, function () {
            Customer::create(['name' => 'Ane Etxeberria', 'email' => 'ane@example.com', 'document_number' => '12345678Z']);
            $owner = $this->a['user'];
            DB::table('users')->where('id', $owner->id)->update(['two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP')]);
            $invited = User::create(['name' => 'Limpieza', 'email' => 'limpieza@a.test', 'password' => 'secret-pass', 'role' => 'limpieza', 'all_properties' => true]);
            DB::table('users')->where('id', $invited->id)->update(['invited_by' => $owner->id]);
            $token = $owner->createToken('api')->plainTextToken;
            $scan = random_bytes(2_500_000); // más de dos trozos de 1 MB
            app(TenantStorage::class)->put('documents/dni.jpg', $scan);
            app(TenantStorage::class)->put('invoices/factura.pdf', '%PDF-1.4 prueba');

            return ['token' => $token, 'scan' => $scan];
        });
    }

    /** Filas del cliente de las tablas con id propio y sin ids de usuario: deben volver idénticas. */
    private function snapshot(Tenant $t): array
    {
        $schema = new TenantSchema;

        return $this->as($t, function () use ($schema, $t) {
            $out = [];
            foreach ($schema->order() as $table) {
                if (in_array($table, TenantSchema::SERIAL_TABLES, true) || isset(TenantSchema::USER_COLUMNS[$table]) || ! $schema->hasId($table)) {
                    $out[$table] = DB::table($table)->where('tenant_id', $t->id)->count();

                    continue;
                }
                $out[$table] = DB::table($table)->where('tenant_id', $t->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            }

            return $out;
        });
    }

    /** Como si fuera otra celda: otra clave maestra y otra APP_KEY. */
    private function otherCell(): void
    {
        config(['tenancy.master_key' => 'base64:'.base64_encode(random_bytes(32)), 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        foreach ([KeyWrapper::class, TenantKeyring::class, TenantTransfer::class, 'encrypter'] as $abstract) {
            app()->forgetInstance($abstract);
        }
        Crypt::clearResolvedInstance('encrypter');
    }

    public function test_exportar_borrar_e_importar_en_otra_celda_deja_al_cliente_igual(): void
    {
        $seed = $this->seedA();
        $tenant = $this->a['tenant'];
        $before = $this->snapshot($tenant);
        $beforeB = $this->snapshot($this->b['tenant']);
        $oldWrapped = DB::table('tenants')->where('id', $tenant->id)->value('wrapped_key');

        // 1. Exportar (bloquea al cliente).
        $this->artisan('tenant:export', ['slug' => 'a', '--file' => $this->file])->assertSuccessful();
        $this->assertSame(TenantTransfer::MOVING, $tenant->fresh()->status);
        $this->get('http://a.pms.test/login')->assertStatus(503)->assertSee('trasladando');
        $this->assertStringStartsWith(Bundle::MAGIC, file_get_contents($this->file));
        $this->assertStringNotContainsString('12345678Z', file_get_contents($this->file));
        $this->assertStringNotContainsString('Ane Etxeberria', file_get_contents($this->file));

        // La clave sale por consola; para el test se vuelve a exportar con una conocida.
        $tenant->forceFill(['status' => TenantTransfer::MOVING])->save();
        $key = Bundle::newKey();
        app(TenantTransfer::class)->export($tenant->fresh(), $this->file, $key);

        // 4 (en la celda vieja): borrar. Aquí, antes de importar, porque es la misma base de datos.
        $this->artisan('tenant:purge', ['slug' => 'a', '--force' => true])->assertSuccessful();
        $this->assertNull(Tenant::find($tenant->id));
        $this->assertSame([], Storage::disk('local')->allFiles("tenants/{$tenant->id}"));
        $this->assertSame(0, DB::table('personal_access_tokens')->count() - DB::table('personal_access_tokens')->where('tokenable_id', $this->b['user']->id)->count());

        // 2. Importar «en otra celda».
        $this->otherCell();
        $this->artisan('tenant:import', ['file' => $this->file, '--key' => $key])->assertSuccessful();

        $imported = Tenant::findOrFail($tenant->id);
        $this->assertSame(TenantTransfer::MOVING, $imported->status);
        $this->assertNotSame($oldWrapped, DB::table('tenants')->where('id', $tenant->id)->value('wrapped_key'));
        $this->assertEquals($before, $this->snapshot($imported));
        $this->assertEquals($beforeB, $this->snapshot($this->b['tenant'])); // el otro cliente, intacto

        $this->as($imported, function () use ($seed) {
            // Cifrado con la clave del cliente: se lee con la clave reenvuelta.
            $this->assertSame('12345678Z', Customer::where('email', 'ane@example.com')->firstOrFail()->document_number);
            // Usuarios con ids nuevos y referencias traducidas.
            $owner = User::where('email', 'recepcion@a.test')->firstOrFail();
            $invited = User::where('email', 'limpieza@a.test')->firstOrFail();
            $this->assertSame($owner->id, $invited->invited_by);
            $this->assertSame('JBSWY3DPEHPK3PXP', Crypt::decryptString($owner->two_factor_secret)); // con la APP_KEY nueva
            $this->assertSame($owner->id, DB::table('invoices')->value('created_by'));
            $this->assertTrue(DB::table('property_user')->whereNotIn('user_id', User::pluck('id'))->doesntExist());
            // Ciclo reserva ↔ factura restaurado.
            $r = Reservation::findOrFail($this->a['reservation']->id);
            $this->assertNotNull($r->invoice_id);
            $this->assertSame($r->id, DB::table('invoices')->where('id', $r->invoice_id)->value('reservation_id'));
            // Ficheros, también el de varios trozos.
            $this->assertSame($seed['scan'], app(TenantStorage::class)->get('documents/dni.jpg'));
            $this->assertSame('%PDF-1.4 prueba', app(TenantStorage::class)->get('invoices/factura.pdf'));
        });

        // 3. Activado (aquí directamente): el token de API sigue valiendo.
        $imported->forceFill(['status' => Tenant::ACTIVE])->save();
        $this->withToken($seed['token'])->getJson('http://a.pms.test/api/me')->assertOk()->assertJsonPath('email', 'recepcion@a.test');
    }

    public function test_un_fichero_manipulado_o_con_otra_clave_no_importa_nada(): void
    {
        $this->seedA();
        $tenant = $this->a['tenant'];
        $tenant->forceFill(['status' => TenantTransfer::MOVING])->save();
        $key = Bundle::newKey();
        app(TenantTransfer::class)->export($tenant->fresh(), $this->file, $key);
        app(TenantTransfer::class)->purge($tenant->fresh());

        $transfer = app(TenantTransfer::class);
        $fail = function (string $file, string $key, string $message) use ($transfer, $tenant) {
            try {
                $transfer->import($file, $key);
                $this->fail('Debía fallar');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertNull(Tenant::find($tenant->id));
            $this->assertSame([], Storage::disk('local')->allFiles("tenants/{$tenant->id}"));
        };

        $fail($this->file, Bundle::newKey(), 'no corresponde');

        $lines = file($this->file, FILE_IGNORE_NEW_LINES);
        $cut = tempnam(sys_get_temp_dir(), 'kaku');
        file_put_contents($cut, implode("\n", array_slice($lines, 0, -1))."\n"); // sin el final
        $fail($cut, $key, 'incompleto');

        [$l1, $l2] = [$lines[2], $lines[3]];
        $lines[2] = $l2;
        $lines[3] = $l1;
        file_put_contents($cut, implode("\n", $lines)."\n"); // desordenado
        $fail($cut, $key, 'desordenado');
        @unlink($cut);

        // Bien, sí entra; y una segunda vez no.
        $transfer->import($this->file, $key);
        $this->assertNotNull(Tenant::find($tenant->id));
        $this->expectExceptionMessage('ya existe');
        $transfer->import($this->file, $key);
    }

    public function test_el_esquema_declara_todas_las_columnas_de_usuario_y_tiene_orden(): void
    {
        $schema = new TenantSchema;
        $this->assertSame([], $schema->unknownUserColumns());
        $order = $schema->order();
        $this->assertLessThan(array_search('reservations', $order), array_search('units', $order));
        $this->assertLessThan(array_search('property_user', $order), array_search('users', $order));
        $this->assertContains('reservation_id', $schema->deferred('invoices'));
        $this->assertContains('rectified_invoice_id', $schema->deferred('invoices')); // a la misma tabla
    }

    public function test_solo_se_exporta_un_cliente_bloqueado_y_se_puede_anular(): void
    {
        $this->expectException(RuntimeException::class);
        try {
            app(TenantTransfer::class)->export($this->a['tenant'], $this->file, Bundle::newKey());
        } finally {
            $this->artisan('tenant:export', ['slug' => 'a', '--file' => $this->file])->assertSuccessful();
            $this->artisan('tenant:export', ['slug' => 'a', '--cancel' => true])->assertSuccessful();
            $this->assertSame(Tenant::ACTIVE, $this->a['tenant']->fresh()->status);
            $this->artisan('tenant:purge', ['slug' => 'a', '--force' => true])->assertFailed(); // activo: no se borra
        }
    }

    public function test_el_directorio_cambia_la_ruta_solo_si_la_celda_de_destino_tiene_al_cliente(): void
    {
        $here = Cell::create(['id' => config('cells.id'), 'name' => 'aquí', 'region' => 'eu-west', 'base_url' => 'https://aqui.pms.example', 'capacity' => 10]);
        Cell::create(['id' => 'cell-b', 'name' => 'b', 'region' => 'eu-west', 'base_url' => 'https://cell-b.pms.example', 'capacity' => 10]);
        $entry = DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => $here->id, 'status' => 'active']);
        config(['services.cells.internal_token' => 'tok']);

        Http::fakeSequence('cell-b.pms.example/*')
            ->push(['message' => 'No está en esta celda.'], 404)
            ->push(['id' => $entry->id, 'slug' => 'a', 'status' => 'active'])
            ->push(['id' => $entry->id, 'slug' => 'a', 'status' => 'moving'])
            ->push(['message' => 'Actualizado.']);

        $this->artisan('tenant:move', ['slug' => 'a', 'cell' => 'cell-b'])->assertFailed(); // no importado
        $this->artisan('tenant:move', ['slug' => 'a', 'cell' => 'cell-b'])->assertFailed(); // no está en traslado
        $this->assertSame($here->id, $entry->fresh()->cell_id);

        $this->artisan('tenant:move', ['slug' => 'a', 'cell' => 'cell-b'])->assertSuccessful();
        $this->assertSame('cell-b', $entry->fresh()->cell_id);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->url() === "https://cell-b.pms.example/internal/tenants/{$entry->id}/status"
            && $r['status'] === 'active' && $r->header('Authorization')[0] === 'Bearer tok');
        $this->getJson("http://localhost/directory/resolve/a")->assertJsonPath('cell_url', 'https://cell-b.pms.example');
    }

    public function test_la_api_interna_dice_si_el_cliente_esta_en_la_celda(): void
    {
        config(['services.cells.internal_token' => 'tok']);
        $id = $this->a['tenant']->id;
        $this->getJson("http://localhost/internal/tenants/{$id}")->assertUnauthorized();
        $this->withToken('tok')->getJson("http://localhost/internal/tenants/{$id}")->assertOk()->assertJsonPath('status', 'active')->assertJsonMissingPath('wrapped_key');
        $this->withToken('tok')->getJson('http://localhost/internal/tenants/'.\Illuminate\Support\Str::uuid())->assertNotFound();
        $this->withToken('tok')->putJson("http://localhost/internal/tenants/{$id}/status", ['status' => 'moving'])->assertOk();
        $this->assertSame('moving', $this->a['tenant']->fresh()->status);
    }
}
