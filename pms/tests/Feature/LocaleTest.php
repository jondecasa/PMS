<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Idioma: navegador, ?lang= en páginas públicas y preferencia guardada del usuario. */
class LocaleTest extends TestCase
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

    public function test_sin_preferencia_usa_el_idioma_del_navegador(): void
    {
        $this->withHeader('Accept-Language', 'en-GB,en;q=0.9')->get($this->url('/login'))
            ->assertInertia(fn ($p) => $p->where('locale', 'en'));
        $this->withHeader('Accept-Language', 'fr-FR,fr;q=0.9')->get($this->url('/login'))
            ->assertInertia(fn ($p) => $p->where('locale', 'es')); // idioma no soportado: español
    }

    public function test_lang_en_la_url_se_recuerda_en_la_sesion(): void
    {
        $this->get($this->url('/login?lang=en'))->assertInertia(fn ($p) => $p->where('locale', 'en'));
        $this->get($this->url('/login'))->assertInertia(fn ($p) => $p->where('locale', 'en'));
        $this->get($this->url('/login?lang=xx'))->assertInertia(fn ($p) => $p->where('locale', 'en'));
    }

    public function test_el_usuario_guarda_su_idioma_y_los_mensajes_salen_traducidos(): void
    {
        $user = $this->a['user'];
        $this->actingAs($user)->post($this->url('/idioma'), ['locale' => 'en'])->assertRedirect();
        $this->assertSame('en', $this->ctx()->run($this->a['tenant'], fn () => $user->fresh()->locale));

        // Mensajes del servidor en inglés, con su formato de importes.
        $r = $this->a['reservation'];
        $this->post($this->url("/reservas/{$r->id}/cancelar"))->assertSessionHas('success', "Booking {$r->code} cancelled.");
        $this->get($this->url('/configuracion'))->assertInertia(fn ($p) => $p
            ->where('locale', 'en')
            ->where('roles.propietario.label', 'Owner'));

        // Validación en inglés.
        $this->post($this->url('/configuracion/tipologias'), [])->assertSessionHasErrors(['name' => 'The name field is required.']);

        $this->post($this->url('/idioma'), ['locale' => 'de'])->assertSessionHasErrors('locale');
    }

    public function test_al_entrar_se_aplica_el_idioma_guardado(): void
    {
        $this->ctx()->run($this->a['tenant'], fn () => $this->a['user']->forceFill(['locale' => 'en'])->save());

        $this->post($this->url('/login'), ['email' => $this->a['user']->email, 'password' => 'secret-pass']);
        $this->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('locale', 'en'));
    }

    public function test_en_espanol_la_validacion_sale_en_espanol(): void
    {
        $this->actingAs($this->a['user'])->post($this->url('/configuracion/tipologias'), [])
            ->assertSessionHasErrors(['name' => 'Falta el nombre.']);
    }

    public function test_las_paginas_de_error_son_de_la_marca_y_en_el_idioma_del_navegador(): void
    {
        $this->get($this->url('/no-existe'))->assertNotFound()
            ->assertSee('No encontramos esta página')->assertSee(config('app.name'))
            ->assertDontSee('Laravel')->assertHeaderMissing('X-Powered-By');
        $this->withHeader('Accept-Language', 'en-GB,en;q=0.9')->get($this->url('/no-existe'))
            ->assertNotFound()->assertSee('We couldn&#039;t find this page', false);
    }

    public function test_el_diccionario_ingles_es_json_valido_y_mantiene_los_marcadores(): void
    {
        $en = json_decode(file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($en as $es => $text) {
            preg_match_all('/:\w+/', $es, $a);
            preg_match_all('/:\w+/', $text, $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], "Marcadores distintos en «{$es}»");
        }
    }
}
