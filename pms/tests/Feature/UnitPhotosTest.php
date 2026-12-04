<?php

namespace Tests\Feature;

use App\Modules\BookingEngine\BookingEngine;
use App\Modules\Properties\Models\UnitPhoto;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Fotos de las unidades: subida, tamaños, orden, borrado, descarga pública y aislamiento entre clientes. */
class UnitPhotosTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function unit(): \App\Modules\Properties\Models\Unit
    {
        return $this->a['units'][0];
    }

    /** @return array<int, UnitPhoto> */
    private function photos(): array
    {
        return $this->as(fn () => UnitPhoto::where('unit_id', $this->unit()->id)->orderBy('sort')->get()->all());
    }

    private function upload(array $files)
    {
        $this->actingAs($this->a['user']);

        return $this->post($this->url("/configuracion/unidades/{$this->unit()->id}/fotos"), ['photos' => $files]);
    }

    public function test_sube_varias_fotos_en_webp_reducidas_y_sin_el_original(): void
    {
        $this->upload([UploadedFile::fake()->image('salon.jpg', 3000, 2000), UploadedFile::fake()->image('bano.png', 800, 600)])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $photos = $this->photos();
        $this->assertCount(2, $photos);
        $this->assertSame([0, 1], array_map(fn ($p) => $p->sort, $photos));
        $this->assertSame([1600, 1067], [$photos[0]->width, $photos[0]->height]); // se reduce el lado mayor
        $this->assertSame([800, 600], [$photos[1]->width, $photos[1]->height]);   // no se amplía
        $this->assertSame('salon.jpg', $photos[0]->original_name);

        $base = "tenants/{$this->a['tenant']->id}/fotos/{$this->unit()->id}";
        $files = Storage::disk('local')->allFiles($base);
        sort($files);
        $this->assertCount(4, $files); // grande y miniatura de cada una
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring(Storage::disk('local')->get("{$base}/{$photos[0]->id}.webp"))[2]);
        $this->assertSame(480, getimagesizefromstring(Storage::disk('local')->get("{$base}/{$photos[0]->id}-mini.webp"))[0]);
    }

    public function test_rechaza_lo_que_no_es_una_imagen_y_el_exceso_de_fotos(): void
    {
        $this->upload([UploadedFile::fake()->createWithContent('falsa.jpg', 'no soy una imagen')])->assertSessionHasErrors('photos');
        $this->upload([UploadedFile::fake()->create('menu.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photos.0');
        $this->assertCount(0, $this->photos());

        $this->upload(array_map(fn ($i) => UploadedFile::fake()->image("f{$i}.jpg", 40, 30), range(1, 19)))->assertSessionHasNoErrors();
        $this->upload([UploadedFile::fake()->image('a.jpg', 40, 30), UploadedFile::fake()->image('b.jpg', 40, 30)])->assertSessionHasErrors('photos');
        $this->assertCount(19, $this->photos());
    }

    public function test_ordena_y_borra_manteniendo_la_portada(): void
    {
        $this->upload([UploadedFile::fake()->image('1.jpg', 40, 30), UploadedFile::fake()->image('2.jpg', 40, 30), UploadedFile::fake()->image('3.jpg', 40, 30)]);
        [$one, $two, $three] = $this->photos();

        $this->patch($this->url("/configuracion/fotos/{$three->id}/orden"), ['direction' => 'up'])->assertRedirect();
        $this->patch($this->url("/configuracion/fotos/{$three->id}/orden"), ['direction' => 'up']);
        $this->patch($this->url("/configuracion/fotos/{$three->id}/orden"), ['direction' => 'up']); // ya es la portada: no hace nada
        $this->assertSame([$three->id, $one->id, $two->id], array_map(fn ($p) => $p->id, $this->photos()));

        $this->delete($this->url("/configuracion/fotos/{$three->id}"))->assertSessionHas('success');
        $this->assertSame([[$one->id, 0], [$two->id, 1]], array_map(fn ($p) => [$p->id, $p->sort], $this->photos()));
        $this->assertFalse(Storage::disk('local')->exists("tenants/{$this->a['tenant']->id}/".$three->file()));
        $this->assertFalse(Storage::disk('local')->exists("tenants/{$this->a['tenant']->id}/".$three->file('thumb')));
    }

    public function test_la_foto_se_sirve_publica_pero_solo_en_el_dominio_de_su_cliente(): void
    {
        $this->upload([UploadedFile::fake()->image('1.jpg', 900, 600)]);
        $photo = $this->photos()[0];
        auth()->logout();

        $this->get($this->url("/fotos/{$photo->id}"))->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(480, getimagesizefromstring($this->get($this->url("/fotos/{$photo->id}/mini"))->getContent())[0]);
        $this->get($this->url('/fotos/no-es-un-id'))->assertNotFound();

        $this->makeTenantWithData('b');
        $this->get($this->url("/fotos/{$photo->id}", 'b'))->assertNotFound();
    }

    public function test_otro_cliente_no_puede_tocar_las_fotos(): void
    {
        $this->upload([UploadedFile::fake()->image('1.jpg', 40, 30)]);
        $photo = $this->photos()[0];
        $b = $this->makeTenantWithData('b');

        $this->actingAs($b['user']);
        $this->delete($this->url("/configuracion/fotos/{$photo->id}", 'b'))->assertNotFound();
        $this->post($this->url("/configuracion/unidades/{$this->unit()->id}/fotos", 'b'), ['photos' => [UploadedFile::fake()->image('x.jpg', 40, 30)]])->assertNotFound();
        $this->assertCount(1, $this->photos());
    }

    public function test_sin_permiso_de_configuracion_no_se_suben(): void
    {
        $user = $this->as(fn () => User::create(['name' => 'Recepción', 'email' => 'r2@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($user);

        $this->post($this->url("/configuracion/unidades/{$this->unit()->id}/fotos"), ['photos' => [UploadedFile::fake()->image('x.jpg', 40, 30)]])->assertForbidden();
        $this->assertCount(0, $this->photos());
    }

    public function test_al_borrar_la_unidad_se_borran_sus_fotos(): void
    {
        $this->actingAs($this->a['user']);
        $unit = $this->a['units'][1]; // sin reservas
        $this->post($this->url("/configuracion/unidades/{$unit->id}/fotos"), ['photos' => [UploadedFile::fake()->image('x.jpg', 40, 30)]])->assertSessionHasNoErrors();

        $this->delete($this->url("/configuracion/unidades/{$unit->id}"))->assertSessionHas('success');

        $this->assertSame(0, $this->as(fn () => UnitPhoto::count()));
        $this->assertSame([], Storage::disk('local')->allFiles("tenants/{$this->a['tenant']->id}/fotos"));
    }

    public function test_el_motor_de_reservas_ensena_las_fotos_de_la_tipologia(): void
    {
        $this->upload([UploadedFile::fake()->image('1.jpg', 40, 30), UploadedFile::fake()->image('2.jpg', 40, 30)]);
        $this->actingAs($this->a['user']);
        $this->post($this->url("/configuracion/unidades/{$this->a['units'][1]->id}/fotos"), ['photos' => [UploadedFile::fake()->image('3.jpg', 40, 30)]]);
        [$one, $two] = $this->photos();

        $photos = $this->as(fn () => app(BookingEngine::class)->photos($this->a['property'], $this->unit()->unit_type_id));

        $this->assertCount(3, $photos);
        $this->assertSame(["/fotos/{$one->id}", "/fotos/{$one->id}/mini"], [$photos[0]['url'], $photos[0]['thumb']]);
        $this->assertSame($two->id, $photos[1]['id']); // primero las de la primera unidad, en su orden
    }
}
