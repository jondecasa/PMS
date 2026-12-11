<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

/** Páginas de error: dentro de la aplicación con sesión o en navegación de Inertia; estáticas el resto. */
class ErrorPagesTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    public function test_con_sesion_el_404_sale_dentro_de_la_aplicacion(): void
    {
        $this->actingAs($this->a['user'])->get($this->url('/groups/'.Str::uuid()))
            ->assertNotFound()
            ->assertInertia(fn ($p) => $p->component('Error')->where('status', 404)
                ->has('user_properties')->where('auth.user.id', $this->a['user']->id));
    }

    public function test_en_navegacion_de_inertia_tambien_sin_sesion(): void
    {
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Requested-With' => 'XMLHttpRequest'])
            ->get($this->url('/no-existe'))
            ->assertNotFound()->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'Error')->assertJsonPath('props.status', 404);
    }

    public function test_sin_sesion_la_pagina_es_la_estatica_de_la_marca(): void
    {
        $this->get($this->url('/no-existe'))->assertNotFound()
            ->assertSee('No encontramos esta página')->assertDontSee('data-page', false);
    }

    public function test_las_peticiones_json_reciben_json(): void
    {
        $this->actingAs($this->a['user'])->getJson($this->url('/groups/'.Str::uuid()))
            ->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_formulario_con_la_sesion_caducada_vuelve_atras_con_un_aviso(): void
    {
        // En los tests no se comprueba el token CSRF: una ruta que da el 419 a propósito.
        \Illuminate\Support\Facades\Route::middleware('web')->post('/_prueba-419', fn () => abort(419));
        $this->actingAs($this->a['user'])
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => $this->url('/today')])
            ->post($this->url('/_prueba-419'))
            ->assertRedirect($this->url('/today'))->assertSessionHas('error');
    }
}
