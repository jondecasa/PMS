<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** «Mi perfil»: cada usuario cambia su nombre, su idioma y su contraseña. */
class ProfileTest extends TestCase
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

    private function fresh()
    {
        return $this->ctx()->run($this->a['tenant'], fn () => $this->a['user']->fresh());
    }

    public function test_muestra_el_perfil_con_el_idioma_actual(): void
    {
        $this->actingAs($this->a['user'])->get($this->url('/perfil'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Profile')
                ->where('profile.email', $this->a['user']->email)
                ->where('profile.locale', 'es')
                ->where('locales.en', 'English'));
    }

    public function test_guarda_nombre_e_idioma_y_se_aplica_en_adelante(): void
    {
        $this->actingAs($this->a['user'])
            ->put($this->url('/perfil'), ['name' => 'Ane Recepción', 'locale' => 'en'])
            ->assertRedirect()->assertSessionHas('success', 'Profile saved.');

        $u = $this->fresh();
        $this->assertSame('Ane Recepción', $u->name);
        $this->assertSame('en', $u->locale);
        $this->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('locale', 'en'));

        $this->put($this->url('/perfil'), ['name' => '', 'locale' => 'de'])->assertSessionHasErrors(['name', 'locale']);
    }

    public function test_cambia_la_contrasena_solo_con_la_actual(): void
    {
        $this->actingAs($this->a['user']);

        $this->put($this->url('/perfil/contrasena'), [
            'current_password' => 'mal', 'password' => 'nueva-clave-123', 'password_confirmation' => 'nueva-clave-123',
        ])->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.']);

        $this->put($this->url('/perfil/contrasena'), [
            'current_password' => 'secret-pass', 'password' => 'secret-pass', 'password_confirmation' => 'secret-pass',
        ])->assertSessionHasErrors(['password' => 'La nueva contraseña tiene que ser distinta de la actual.']);

        $this->put($this->url('/perfil/contrasena'), [
            'current_password' => 'secret-pass', 'password' => 'nueva-clave-123', 'password_confirmation' => 'otra',
        ])->assertSessionHasErrors('password');

        $this->put($this->url('/perfil/contrasena'), [
            'current_password' => 'secret-pass', 'password' => 'nueva-clave-123', 'password_confirmation' => 'nueva-clave-123',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Contraseña cambiada.');

        $this->assertTrue(Hash::check('nueva-clave-123', $this->fresh()->password));
    }

    public function test_sin_sesion_no_hay_perfil(): void
    {
        $this->get($this->url('/perfil'))->assertRedirect();
        $this->put($this->url('/perfil'), ['name' => 'X', 'locale' => 'en'])->assertRedirect();
    }

    public function test_el_administrador_fija_o_quita_el_idioma_de_un_miembro_del_equipo(): void
    {
        $this->actingAs($this->a['user']);
        $base = ['name' => 'Mikel', 'email' => 'mikel@a.test', 'password' => 'una-clave-larga', 'role' => 'recepcion', 'all_properties' => true];

        $this->post($this->url('/configuracion/equipo'), $base + ['locale' => 'en'])->assertSessionHasNoErrors();
        $mikel = $this->ctx()->run($this->a['tenant'], fn () => \App\Models\User::where('email', 'mikel@a.test')->firstOrFail());
        $this->assertSame('en', $mikel->locale);

        // «El de su navegador»: vuelve a null.
        $this->put($this->url("/configuracion/equipo/{$mikel->id}"), ['password' => '', 'locale' => ''] + $base)->assertSessionHasNoErrors();
        $this->assertNull($this->ctx()->run($this->a['tenant'], fn () => $mikel->fresh()->locale));

        $this->post($this->url('/configuracion/equipo'), ['email' => 'otro@a.test', 'locale' => 'xx'] + $base)->assertSessionHasErrors('locale');
    }
}
