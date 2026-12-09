<?php

namespace Tests\Feature;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\GuestEmails\Models\GuestEmailTemplate;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Emails automáticos al huésped: confirmación, recordatorio, llegada y reseña. */
class GuestEmailsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-01 09:00:00'); // Europe/Madrid
        $this->a = $this->makeTenantWithData('a'); // Doble, A1 y A2
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function rule(string $kind, array $attrs = []): void
    {
        $this->in(fn () => GuestEmailRule::updateOrCreate(['property_id' => $this->a['property']->id, 'kind' => $kind], ['enabled' => true, 'send_hour' => 10] + $attrs + GuestEmails::DEFAULTS[$kind]));
    }

    private function book(array $data = []): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-04', 'departure' => '2027-02-06',
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@example.test',
        ]));
    }

    private function due(string $at): int
    {
        return $this->in(fn () => app(GuestEmails::class)->sendDue($this->a['property']->fresh(), CarbonImmutable::parse($at, 'Europe/Madrid')));
    }

    public function test_la_confirmacion_solo_sale_si_esta_activada_y_por_defecto_solo_a_directas(): void
    {
        $this->book();
        Mail::assertNothingSent();

        $this->rule('confirmation');
        $r = $this->book(['unit_id' => $this->a['units'][0]->id]);
        Mail::assertSent(GuestMessageMail::class, function (GuestMessageMail $m) use ($r) {
            return $m->hasTo('lucia@example.test')
                && $m->subjectLine === "Reserva confirmada en Alojamiento a ({$r->code})"
                && str_contains($m->body, 'Hola, Lucía:')
                && str_contains($m->body, 'Llegada: jueves 4 de febrero de 2027')
                && str_contains($m->body, 'Salida: sábado 6 de febrero de 2027 (2 noches)')
                && str_contains($m->body, 'Importe total: 220,00 €');
        });
        $this->in(fn () => $this->assertSame('sent', GuestEmailLog::where('reservation_id', $r->id)->sole()->status));

        // Una de Booking no (Booking ya envía la suya)…
        $this->book(['arrival' => '2027-02-10', 'departure' => '2027-02-12', 'channel' => 'booking', 'total' => '200']);
        Mail::assertSentCount(1);
        // …salvo que se pida.
        $this->rule('confirmation', ['include_channels' => true]);
        $this->book(['arrival' => '2027-02-14', 'departure' => '2027-02-16', 'channel' => 'booking', 'total' => '200']);
        Mail::assertSentCount(2);
    }

    public function test_idioma_de_la_reserva_y_texto_propio_con_marcadores(): void
    {
        $this->rule('confirmation');
        $this->book(['locale' => 'en']);
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => str_starts_with($m->subjectLine, 'Booking confirmed at Alojamiento a')
            && str_contains($m->body, 'Arrival: Thursday, February 4, 2027') && str_contains($m->body, '€220.00'));

        $this->in(fn () => GuestEmailTemplate::create(['property_id' => $this->a['property']->id, 'kind' => 'confirmation', 'locale' => 'es', 'subject' => '¡Hecho, {nombre}!', 'body' => '{titular}: {unidad}, {personas} personas, del {llegada} al {salida}. Código {codigo}.']));
        $r = $this->book(['unit_id' => $this->a['units'][0]->id, 'adults' => 1]);
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->subjectLine === '¡Hecho, Lucía!'
            && $m->body === "Lucía Martín: Doble, 1 personas, del jueves 4 de febrero de 2027 al sábado 6 de febrero de 2027. Código {$r->code}.");
    }

    public function test_recordatorio_con_enlace_de_checkin_a_su_hora_y_una_sola_vez(): void
    {
        $this->rule('reminder'); // 3 días antes, desde las 10
        $r = $this->book(); // llega el jueves 4
        $this->book(['arrival' => '2027-02-10', 'departure' => '2027-02-12']); // lejos: aún no

        $this->assertSame(0, $this->due('2027-02-01 09:30')); // antes de las 10
        $this->assertSame(1, $this->due('2027-02-01 10:05'));
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => preg_match('#/checkin/[A-Za-z0-9]{48}#', $m->body) === 1);
        $this->assertNotNull($this->in(fn () => $r->fresh()->checkin_link_sent_at));

        $this->assertSame(0, $this->due('2027-02-01 11:05')); // no se repite
        $this->assertSame(0, $this->due('2027-02-02 10:05'));

        // Quien ya hizo el check-in online no lo recibe (queda apuntado como descartado).
        $other = $this->book(['unit_id' => $this->a['units'][0]->id, 'arrival' => '2027-02-05', 'departure' => '2027-02-07']);
        $this->in(fn () => $other->forceFill(['online_checkin_at' => now()])->save());
        $this->assertSame(0, $this->due('2027-02-02 10:05'));
        $this->in(fn () => $this->assertSame('skipped', GuestEmailLog::where('reservation_id', $other->id)->sole()->status));
        Mail::assertSentCount(1);
    }

    public function test_instrucciones_de_llegada_y_resena_tras_la_salida(): void
    {
        $this->in(fn () => $this->a['property']->forceFill(['address' => 'Calle Mayor 1', 'city' => 'Ronda', 'review_url' => 'https://g.page/r/abc/review'])->save());
        $this->rule('arrival'); // 1 día antes
        $this->rule('review');  // 1 día después
        $r = $this->book();

        $this->assertSame(0, $this->due('2027-02-02 10:00'));
        $this->assertSame(1, $this->due('2027-02-03 10:00'));
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => str_contains($m->body, 'Dirección: Calle Mayor 1, Ronda'));

        $this->in(fn () => $r->forceFill(['status' => Reservation::CHECKED_OUT])->save());
        $this->assertSame(0, $this->due('2027-02-06 12:00')); // el mismo día de la salida, no
        $this->assertSame(1, $this->due('2027-02-07 10:00'));
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => str_contains($m->body, 'https://g.page/r/abc/review'));
        $this->assertSame(0, $this->due('2027-02-08 10:00'));
    }

    public function test_un_fallo_se_reintenta_hasta_tres_veces(): void
    {
        $this->rule('reminder');
        $r = $this->book();
        $this->in(fn () => GuestEmailTemplate::create(['property_id' => $this->a['property']->id, 'kind' => 'reminder', 'locale' => 'es', 'subject' => 'x', 'body' => 'y']));
        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('SMTP caído'));

        foreach (range(10, 14) as $h) {
            $this->due("2027-02-01 {$h}:05");
        }
        $logs = $this->in(fn () => GuestEmailLog::where('reservation_id', $r->id)->get());
        $this->assertCount(3, $logs);
        $this->assertSame(['failed'], $logs->pluck('status')->unique()->values()->all());
        $this->assertSame('SMTP caído', $logs->first()->error);
    }

    public function test_configuracion_vista_previa_y_envio_manual(): void
    {
        $user = $this->a['user'];
        $pid = $this->a['property']->id;
        [$s, $b] = GuestEmails::defaultText('review');
        $payload = fn (array $es = []) => ['enabled' => true, 'offset_days' => 2, 'send_hour' => 18, 'include_channels' => true, 'templates' => [
            'es' => $es + ['subject' => $s, 'body' => $b],
            'en' => ['subject' => __($s, [], 'en'), 'body' => __($b, [], 'en')],
        ]];

        // Pedir reseñas sin enlace donde dejarlas: no.
        $this->actingAs($user)->put($this->url("/configuracion/emails/{$pid}/review"), $payload())->assertSessionHasErrors('enabled');
        $this->actingAs($user)->put($this->url("/configuracion/emails/{$pid}"), ['review_url' => 'https://g.page/r/abc/review', 'reply_to' => 'reservas@a.test'])->assertSessionHas('success');
        $this->actingAs($user)->put($this->url("/configuracion/emails/{$pid}/review"), $payload())->assertSessionHas('success');
        $this->in(function () {
            $this->assertSame([true, 2, 18], [GuestEmailRule::sole()->enabled, GuestEmailRule::sole()->offset_days, GuestEmailRule::sole()->send_hour]);
            $this->assertSame(0, GuestEmailTemplate::count()); // igual que el de por defecto: no se guarda
        });

        $this->actingAs($user)->put($this->url("/configuracion/emails/{$pid}/review"), $payload(['body' => 'Gracias {nombre} {apellidos}']))
            ->assertSessionHasErrors('templates.es.body');
        $this->actingAs($user)->put($this->url("/configuracion/emails/{$pid}/review"), $payload(['body' => 'Gracias, {nombre}: {enlace_resena}']))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame('Gracias, {nombre}: {enlace_resena}', GuestEmailTemplate::sole()->body));

        $this->actingAs($user)->postJson($this->url("/configuracion/emails/{$pid}/reminder/vista-previa"), ['locale' => 'es', 'subject' => 'Hola {nombre}', 'body' => 'Enlace: {enlace_checkin}'])
            ->assertOk()->assertJsonPath('subject', 'Hola Titular')->assertJsonPath('code', $this->a['reservation']->code);
        $this->assertNull($this->in(fn () => $this->a['reservation']->fresh()->checkin_token_hash)); // la vista previa no genera enlaces

        // Envío manual desde la reserva y su registro en la ficha.
        $r = $this->book();
        $this->actingAs($user)->patch($this->url("/reservas/{$r->id}/idioma"), ['locale' => 'en'])->assertSessionHas('success');
        $this->actingAs($user)->post($this->url("/reservas/{$r->id}/emails"), ['kind' => 'arrival'])->assertSessionHas('success');
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => str_starts_with($m->subjectLine, 'How to get to') && $m->replyToAddress === 'reservas@a.test');
        $this->actingAs($user)->getJson($this->url("/reservas/{$r->id}"))->assertJsonPath('emails.0.kind', 'arrival')
            ->assertJsonPath('emails.0.manual', true)->assertJsonPath('emails.0.user', 'Recepción')->assertJsonPath('locale', 'en');

        // Sin email: se avisa.
        $this->actingAs($user)->post($this->url("/reservas/{$this->a['reservation']->id}/emails"), ['kind' => 'arrival'])->assertSessionHas('error');
    }
}
