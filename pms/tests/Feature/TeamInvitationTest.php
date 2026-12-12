<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Access\Invitations;
use App\Modules\Access\Mail\TeamInvitationMail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Invitación al equipo por email: enviar, aceptar, caducar, reenviar y cancelar. */
class TeamInvitationTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        Mail::fake();
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    /** Invita a Marta y devuelve el enlace del email. */
    private function invite(array $extra = []): string
    {
        $this->actingAs($this->a['user'])->post($this->url('/settings/team'), [
            'name' => 'Marta Ruiz', 'email' => 'marta@a.test', 'role' => 'recepcion', 'locale' => 'en',
            'all_properties' => false, 'property_ids' => [$this->a['property']->id], ...$extra,
        ])->assertSessionHas('success');

        $url = null;
        Mail::assertSent(TeamInvitationMail::class, function (TeamInvitationMail $m) use (&$url) {
            $url = $m->url;

            return $m->hasTo('marta@a.test') && ! str_contains($m->render(), 'Marta Ruiz') && str_contains($m->render(), 'Marta') && $m->tenant === $this->a['tenant']->name && $m->inviter === 'Recepción' && $m->locale === 'en';
        });

        return $url;
    }

    public function test_invitar_y_aceptar_eligiendo_la_contrasena(): void
    {
        $url = $this->invite();
        $this->assertMatchesRegularExpression('#^http://a\.pms\.test/invitation/[A-Za-z0-9]{48}$#', $url);
        $path = parse_url($url, PHP_URL_PATH);

        // Existe ya, con sus accesos, pero sin contraseña conocida: no puede entrar.
        $this->as(function () {
            $u = User::where('email', 'marta@a.test')->first();
            $this->assertTrue(Invitations::pending($u));
            $this->assertSame([$this->a['property']->id], $u->properties->pluck('id')->all());
        });
        $this->actingAs($this->a['user'])->get($this->url('/settings?tab=team'))
            ->assertInertia(fn (Assert $p) => $p->where('users', fn ($users) => collect($users)->firstWhere('email', 'marta@a.test')['invited_at'] !== null));

        Auth::logout();
        $this->get($this->url($path))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Auth/Invitation')->where('invitee.email', 'marta@a.test'));

        // Contraseñas distintas o cortas: no.
        $this->post($this->url($path), ['password' => 'una-clave-larga', 'password_confirmation' => 'otra-clave-larga'])->assertSessionHasErrors('password');
        $this->post($this->url($path), ['password' => 'corta', 'password_confirmation' => 'corta'])->assertSessionHasErrors('password');

        $this->post($this->url($path), ['password' => 'mi-clave-segura', 'password_confirmation' => 'mi-clave-segura'])->assertRedirect('/today');
        $this->assertAuthenticated();
        $this->as(function () {
            $u = User::where('email', 'marta@a.test')->first();
            $this->assertFalse(Invitations::pending($u));
            $this->assertTrue(Hash::check('mi-clave-segura', $u->password));
            $this->assertNotNull($u->email_verified_at);
        });

        // El enlace sirve una vez.
        Auth::logout();
        $this->get($this->url($path))->assertInertia(fn (Assert $p) => $p->where('invitee', null));
        $this->post($this->url($path), ['password' => 'otra-clave-mas', 'password_confirmation' => 'otra-clave-mas'])->assertSessionHas('error');

        // Y entra con su contraseña como cualquiera.
        $this->post($this->url('/login'), ['email' => 'marta@a.test', 'password' => 'mi-clave-segura'])->assertRedirect('/today');
    }

    public function test_el_enlace_caduca_y_al_reenviar_el_anterior_deja_de_valer(): void
    {
        $old = parse_url($this->invite(), PHP_URL_PATH);
        $marta = $this->as(fn () => User::where('email', 'marta@a.test')->first());

        $this->travel(Invitations::DAYS + 1)->days();
        $this->get($this->url($old))->assertInertia(fn (Assert $p) => $p->where('invitee', null));
        $this->actingAs($this->a['user'])->get($this->url('/settings?tab=team'))
            ->assertInertia(fn (Assert $p) => $p->where('users', fn ($users) => collect($users)->firstWhere('email', 'marta@a.test')['invitation_expired'] === true));

        Mail::fake();
        $this->actingAs($this->a['user'])->post($this->url("/settings/team/{$marta->id}/invitation"))->assertSessionHas('success');
        $new = null;
        Mail::assertSent(TeamInvitationMail::class, function ($m) use (&$new) {
            $new = parse_url($m->url, PHP_URL_PATH);

            return true;
        });
        $this->assertNotSame($old, $new);

        Auth::logout();
        $this->get($this->url($old))->assertInertia(fn (Assert $p) => $p->where('invitee', null));
        $this->post($this->url($new), ['password' => 'mi-clave-segura', 'password_confirmation' => 'mi-clave-segura'])->assertRedirect('/today');

        // Aceptada: ya no se reenvía ni se cancela.
        $this->actingAs($this->a['user'])->post($this->url("/settings/team/{$marta->id}/invitation"))->assertSessionHas('error');
        $this->actingAs($this->a['user'])->delete($this->url("/settings/team/{$marta->id}/invitation"))->assertSessionHas('error');
    }

    public function test_cancelar_una_invitacion_borra_el_usuario(): void
    {
        $path = parse_url($this->invite(), PHP_URL_PATH);
        $marta = $this->as(fn () => User::where('email', 'marta@a.test')->first());

        $this->actingAs($this->a['user'])->delete($this->url("/settings/team/{$marta->id}/invitation"))->assertSessionHas('success');
        $this->as(fn () => $this->assertNull(User::where('email', 'marta@a.test')->first()));
        Auth::logout();
        $this->get($this->url($path))->assertInertia(fn (Assert $p) => $p->where('invitee', null));
    }

    public function test_con_contrasena_puesta_no_se_envia_invitacion(): void
    {
        $this->actingAs($this->a['user'])->post($this->url('/settings/team'), [
            'name' => 'Iker', 'email' => 'iker@a.test', 'password' => 'clave-de-iker', 'role' => 'limpieza', 'all_properties' => true,
        ])->assertSessionHas('success');
        Mail::assertNothingSent();
        $this->as(fn () => $this->assertFalse(Invitations::pending(User::where('email', 'iker@a.test')->first())));
    }

    public function test_el_enlace_de_un_cliente_no_vale_en_otro(): void
    {
        $path = parse_url($this->invite(), PHP_URL_PATH);
        $this->makeTenantWithData('b');
        Auth::logout();
        $this->get("http://b.pms.test{$path}")->assertInertia(fn (Assert $p) => $p->where('invitee', null));
    }

    public function test_solo_quien_gestiona_el_equipo_invita(): void
    {
        $recep = $this->as(fn () => User::create(['name' => 'Recep', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($recep)->post($this->url('/settings/team'), ['name' => 'X', 'email' => 'x@a.test', 'role' => 'recepcion', 'all_properties' => true])->assertForbidden();
        Mail::assertNothingSent();
    }
}
