<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Activity\Models\ActivityLog;
use App\Modules\Security\Totp;
use App\Modules\Security\TwoFactor;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Doble factor al entrar (TOTP, recuperación, equipo de confianza, obligatorio) y registro de actividad. */
class TwoFactorActivityTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 12:00:00');
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function user(): User
    {
        return $this->in(fn () => User::find($this->a['user']->id));
    }

    private function log(string $event): ?ActivityLog
    {
        return $this->in(fn () => ActivityLog::where('event', $event)->latest('id')->first());
    }

    /** Activa el doble factor por la web y devuelve [secreto, códigos de recuperación]. */
    private function enable(): array
    {
        $this->actingAs($this->a['user']);
        $this->post($this->url('/perfil/doble-factor'), ['current_password' => 'mala'])->assertSessionHasErrors('current_password');
        $this->post($this->url('/perfil/doble-factor'), ['current_password' => 'secret-pass'])->assertSessionHas('success');
        $secret = $this->in(fn () => app(TwoFactor::class)->secret($this->user()));
        $this->get($this->url('/perfil'))->assertInertia(fn (AssertableInertia $p) => $p->where('two_factor.enabled', false)
            ->where('two_factor.setup.secret', trim(chunk_split($secret, 4, ' ')))->etc());

        $this->post($this->url('/perfil/doble-factor/confirmar'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post($this->url('/perfil/doble-factor/confirmar'), ['code' => Totp::code($secret)])->assertSessionHas('recovery_codes');
        $codes = session('recovery_codes');
        $this->assertCount(8, $codes);
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{5}-[2-9A-HJKMNP-Z]{5}$/', $c); // sin 0/O ni 1/I/L
        }
        $this->travel(31)->seconds(); // el siguiente código ya es otro

        return [$secret, $codes];
    }

    private function logout(): void
    {
        $this->post($this->url('/logout'));
        $this->assertGuest();
    }

    public function test_totp_vectores_del_rfc_6238(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame('005924', Totp::code($secret, intdiv(1234567890, 30)));
        $this->assertSame(32, strlen(Totp::secret()));
        $this->assertStringStartsWith('<svg', Totp::qr(Totp::uri($secret, 'Kaku', 'ana@a.test')));
    }

    public function test_activar_y_entrar_con_codigo_recuperacion_y_sin_repetir(): void
    {
        [$secret, $codes] = $this->enable();
        $this->assertNotNull($this->log('auth.two_factor_enabled'));
        $this->logout();

        // La contraseña sola ya no basta.
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass'])->assertRedirect($this->url('/login/codigo'));
        $this->assertGuest();
        $this->get($this->url('/login/codigo'))->assertInertia(fn (AssertableInertia $p) => $p->component('Auth/TwoFactor'));
        $this->post($this->url('/login/codigo'), ['code' => '123456'])->assertSessionHasErrors('code');
        $this->assertNotNull($this->log('auth.two_factor_failed'));

        $code = Totp::code($secret);
        $this->post($this->url('/login/codigo'), ['code' => $code])->assertRedirect();
        $this->assertAuthenticated();
        $this->assertSame('two_factor', $this->log('auth.login')->context['method']);
        $this->logout();

        // El mismo código no vale dos veces.
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass']);
        $this->post($this->url('/login/codigo'), ['code' => $code])->assertSessionHasErrors('code');
        // Uno de recuperación, sí; y solo una vez.
        $this->post($this->url('/login/codigo'), ['code' => strtolower($codes[0])])->assertRedirect();
        $this->assertAuthenticated();
        $this->assertSame(7, $this->log('auth.recovery_code_used')->context['left']);
        $this->logout();
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass']);
        $this->post($this->url('/login/codigo'), ['code' => $codes[0]])->assertSessionHasErrors('code');

        // Cinco fallos: vuelta a la contraseña (pasado el minuto del límite de peticiones).
        $this->travel(61)->seconds();
        for ($i = 0; $i < 4; $i++) {
            $this->post($this->url('/login/codigo'), ['code' => '111111']);
        }
        $this->post($this->url('/login/codigo'), ['code' => Totp::code($secret, Totp::step() + 1)])->assertRedirect($this->url('/login'));
        $this->assertGuest();
    }

    public function test_equipo_de_confianza_30_dias(): void
    {
        [$secret] = $this->enable();
        $this->logout();
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass']);
        $res = $this->post($this->url('/login/codigo'), ['code' => Totp::code($secret), 'trust' => true]);
        $cookie = $res->getCookie('tfa_trust_'.$this->a['user']->id, false);
        $this->assertNotNull($cookie);
        $this->logout();

        $this->withUnencryptedCookie('tfa_trust_'.$this->a['user']->id, $cookie->getValue());
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass'])->assertRedirect($this->url('/hoy'));
        $this->assertAuthenticated();
        $this->assertSame('trusted_device', $this->log('auth.login')->context['method']);
    }

    public function test_desactivar_pide_contrasena(): void
    {
        $this->enable();
        $this->delete($this->url('/perfil/doble-factor'), ['current_password' => 'mala'])->assertSessionHasErrors('current_password');
        $this->delete($this->url('/perfil/doble-factor'), ['current_password' => 'secret-pass'])->assertSessionHas('success');
        $this->assertFalse(app(TwoFactor::class)->enabled($this->user()));
        $this->assertNotNull($this->log('auth.two_factor_disabled'));
    }

    public function test_obligatorio_y_el_administrador_lo_quita(): void
    {
        // Recepcionista a la que el propietario obliga a tenerlo.
        $other = $this->in(fn () => User::create(['name' => 'Luis', 'email' => 'luis@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($this->a['user']);
        $this->put($this->url("/configuracion/equipo/{$other->id}"), ['name' => 'Luis', 'email' => 'luis@a.test', 'role' => 'recepcion', 'all_properties' => true, 'two_factor_required' => true])
            ->assertSessionHas('success');
        $this->logout();

        $this->post($this->url('/login'), ['email' => 'luis@a.test', 'password' => 'secret-pass'])->assertRedirect($this->url('/perfil'));
        $this->get($this->url('/hoy'))->assertRedirect($this->url('/perfil'));
        $this->get($this->url('/perfil'))->assertOk();
        // La activa: ya puede trabajar, pero no desactivarla.
        $this->post($this->url('/perfil/doble-factor'), ['current_password' => 'secret-pass']);
        $secret = $this->in(fn () => app(TwoFactor::class)->secret(User::find($other->id)));
        $this->post($this->url('/perfil/doble-factor/confirmar'), ['code' => Totp::code($secret)]);
        $this->get($this->url('/hoy'))->assertOk();
        $this->delete($this->url('/perfil/doble-factor'), ['current_password' => 'secret-pass'])->assertSessionHas('error');
        $this->logout();

        // Pierde el móvil: el propietario se lo quita.
        $this->actingAs($this->a['user']);
        $this->delete($this->url("/configuracion/equipo/{$this->a['user']->id}/doble-factor"))->assertSessionHas('error'); // el suyo, no
        $this->delete($this->url("/configuracion/equipo/{$other->id}/doble-factor"))->assertSessionHas('success');
        $this->assertFalse($this->in(fn () => app(TwoFactor::class)->enabled(User::find($other->id))));
        $reset = $this->log('auth.two_factor_reset');
        $this->assertSame('Luis', $reset->subject_label);
        $this->assertSame('Recepción', $reset->user_name);
    }

    public function test_la_api_pide_el_codigo(): void
    {
        [$secret] = $this->enable();
        $this->postJson($this->url('/api/auth/token'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass'])
            ->assertStatus(422)->assertJsonPath('two_factor', true);
        $this->postJson($this->url('/api/auth/token'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass', 'code' => Totp::code($secret)])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_registro_de_actividad(): void
    {
        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'mala']);
        $failed = $this->log('auth.login_failed');
        $this->assertSame('recepcion@a.test', $failed->context['email']);
        $this->assertNull($failed->user_id);

        $this->post($this->url('/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass']);
        $this->assertSame('password', $this->log('auth.login')->context['method']);

        // Un cambio en la reserva, con antes y después; uno que no interesa no se apunta.
        $r = $this->a['reservation'];
        $this->in(fn () => $r->fresh()->forceFill(['holder_name' => 'Ana Ruiz', 'adults' => 2])->save());
        $this->in(fn () => $this->a['units'][0]->fresh()->forceFill(['housekeeping_status' => 'dirty'])->save());
        $log = $this->log('reservation.updated');
        $this->assertSame($r->code, $log->subject_label);
        $this->assertSame(['Titular a', 'Ana Ruiz'], $log->changes['holder_name']);
        $this->assertSame('Recepción', $log->user_name);
        $this->assertNull($this->log('unit.updated'));

        // La contraseña consta como cambiada, sin el valor.
        $this->put($this->url('/perfil/contrasena'), ['current_password' => 'secret-pass', 'password' => 'otra-clave-larga', 'password_confirmation' => 'otra-clave-larga'])
            ->assertSessionHas('success');
        $this->assertSame(['***', '***'], $this->log('user.updated')->changes['password']);

        // Pantalla del registro, con filtro por grupo.
        $this->get($this->url('/configuracion/actividad?category=reservation'))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Activity')
                ->where('rows', fn ($rows) => collect($rows)->every(fn ($row) => $row['type'] === 'reservation')
                    && collect($rows)->contains(fn ($row) => $row['what'] === 'Reserva · cambio' && $row['subject'] === $r->code)));
        $this->get($this->url('/configuracion/actividad?category=auth'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('rows', fn ($rows) => collect($rows)->contains(fn ($row) => $row['what'] === 'Entró con contraseña')));

        // Solo administradores.
        $recep = $this->in(fn () => User::create(['name' => 'Luis', 'email' => 'luis@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($recep);
        $this->get($this->url('/configuracion/actividad'))->assertForbidden();

        // Se conserva un año.
        $this->travel(366)->days();
        $this->artisan('activity:prune')->assertSuccessful();
        $this->assertSame(0, $this->in(fn () => ActivityLog::count()));
    }
}
