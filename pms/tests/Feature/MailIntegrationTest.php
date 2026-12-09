<?php

namespace Tests\Feature;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\Mail\Inbox\Inbox;
use App\Modules\Mail\Inbox\InboxReader;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAlert;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Correo propio del alojamiento: envío por su SMTP, lectura del buzón y alertas al equipo. */
class MailIntegrationTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-01 09:00:00');
        $this->a = $this->makeTenantWithData('a');
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function account(array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->a['user'])->put($this->url("/configuracion/correo/{$this->a['property']->id}"), $data + [
            'email' => 'Reservas@Pajar.test', 'from_name' => 'El Pajar', 'smtp_host' => 'smtp.pajar.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls',
            'smtp_username' => '', 'smtp_password' => 'secreto-smtp', 'imap_enabled' => true, 'imap_host' => 'imap.pajar.test', 'imap_port' => 993,
            'imap_encryption' => 'ssl', 'imap_username' => '', 'imap_password' => '', 'imap_same_password' => true, 'imap_folder' => '',
        ]);
    }

    private function book(array $data = []): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-04', 'departure' => '2027-02-06',
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@example.test',
        ]));
    }

    /** Lector de buzón de pruebas: devuelve los mensajes que se le dan. */
    private function inbox(array $messages): object
    {
        $reader = new class($messages) implements InboxReader
        {
            public array $calls = [];

            public function __construct(public array $messages) {}

            public function check(MailAccount $account): void {}

            public function fetch(MailAccount $account, ?int $afterUid, int $days = 7): array
            {
                $this->calls[] = $afterUid;

                return array_values(array_filter($this->messages, fn ($m) => $afterUid === null || $m['uid'] > $afterUid));
            }
        };
        $this->app->instance(InboxReader::class, $reader);

        return $reader;
    }

    private function msg(int $uid, string $from, string $subject, string $body = 'Hola'): array
    {
        return ['uid' => $uid, 'message_id' => "<m{$uid}@x>", 'from_email' => $from, 'from_name' => null, 'subject' => $subject, 'body' => $body, 'date' => CarbonImmutable::now()];
    }

    public function test_la_cuenta_guarda_las_contrasenas_cifradas_y_no_las_muestra(): void
    {
        $this->account(['smtp_password' => ''])->assertSessionHasErrors('smtp_password');
        $this->account(['smtp_host' => 'smtp pajar'])->assertSessionHasErrors('smtp_host');
        $this->account()->assertSessionHasNoErrors();

        $this->in(function () {
            $a = MailAccount::sole();
            $this->assertSame(['reservas@pajar.test', 'secreto-smtp', 'secreto-smtp', 'INBOX'], [$a->email, $a->smtp_password, $a->imap_password, $a->imap_folder]);
            $raw = DB::table('mail_accounts')->first();
            $this->assertStringNotContainsString('secreto', $raw->smtp_password.$raw->imap_password);
        });
        // Sin contraseña nueva se queda la que había.
        $this->account(['smtp_password' => '', 'from_name' => 'Pajar'])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame('secreto-smtp', MailAccount::sole()->smtp_password));

        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p
            ->where('mail.properties.0.account.email', 'reservas@pajar.test')->where('mail.properties.0.account.has_smtp_password', true)
            ->missing('mail.properties.0.account.smtp_password')->missing('mail.properties.0.account.imap_password'));
        $this->assertStringNotContainsString('secreto-smtp', $this->get($this->url('/configuracion'))->getContent());

        $this->delete($this->url("/configuracion/correo/{$this->a['property']->id}"))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(0, MailAccount::count()));
    }

    public function test_los_emails_al_huesped_salen_desde_la_cuenta_del_alojamiento(): void
    {
        $this->in(fn () => GuestEmailRule::create(['property_id' => $this->a['property']->id, 'kind' => 'confirmation', 'enabled' => true, 'send_hour' => 10, 'offset_days' => 0, 'include_channels' => true]));
        // Sin cuenta: el correo de la plataforma.
        $this->book();
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->mailer === null || $m->mailer === config('mail.default'));

        $this->account()->assertSessionHasNoErrors();
        $this->book(['arrival' => '2027-02-10', 'departure' => '2027-02-12', 'holder_email' => 'otro@example.test']);
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo('otro@example.test')
            && $m->mailer === 'property-'.$this->a['property']->id && $m->hasFrom('reservas@pajar.test'));
        $cfg = config('mail.mailers.property-'.$this->a['property']->id);
        $this->assertSame(['smtp', 'smtp.pajar.test', 587, 'reservas@pajar.test', 'secreto-smtp', true], [$cfg['scheme'], $cfg['host'], $cfg['port'], $cfg['username'], $cfg['password'], $cfg['auto_tls']]);

        // Prueba de envío: al usuario que la pide.
        $this->post($this->url("/configuracion/correo/{$this->a['property']->id}/probar-envio"))->assertSessionHas('success');
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo($this->a['user']->email) && str_contains($m->subjectLine, 'Prueba'));
        $this->in(fn () => $this->assertNotNull(MailAccount::sole()->smtp_checked_at));
    }

    public function test_el_buzon_enlaza_los_emails_a_la_reserva_y_avisa(): void
    {
        $r = $this->book();
        $this->account()->assertSessionHasNoErrors();
        $this->put($this->url("/configuracion/correo/{$this->a['property']->id}/alertas/guest_reply"), ['enabled' => true, 'recipients' => ''])->assertSessionHasErrors('recipients');
        $this->put($this->url("/configuracion/correo/{$this->a['property']->id}/alertas/guest_reply"), ['enabled' => true, 'recipients' => 'recepcion@pajar.test, malo'])->assertSessionHasErrors('recipients');
        $this->put($this->url("/configuracion/correo/{$this->a['property']->id}/alertas/guest_reply"), ['enabled' => true, 'recipients' => 'recepcion@pajar.test, gerente@pajar.test'])->assertSessionHas('success');

        $reader = $this->inbox([
            $this->msg(10, 'LUCIA@example.test', 'Llegamos tarde', "Llegaremos a las 23:00.\nGracias"),
            $this->msg(11, 'desconocido@example.test', 'Oferta'),
            $this->msg(12, 'reservas@pajar.test', 'Copia propia'),
        ]);
        $this->post($this->url("/configuracion/correo/{$this->a['property']->id}/probar-buzon"))->assertSessionHas('success');

        $this->in(function () use ($r) {
            $this->assertSame(2, MailMessage::count()); // la copia propia no cuenta
            $m = MailMessage::where('subject', 'Llegamos tarde')->sole();
            $this->assertSame([$r->id, $r->fresh()->customer_id], [$m->reservation_id, $m->customer_id]);
            $this->assertNull(MailMessage::where('subject', 'Oferta')->sole()->reservation_id);
            $this->assertStringNotContainsString('23:00', DB::table('mail_messages')->where('id', $m->id)->value('body')); // cifrado
            $this->assertSame(12, MailAccount::sole()->imap_last_uid);
        });
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo('recepcion@pajar.test') && $m->hasTo('gerente@pajar.test')
            && str_contains($m->subjectLine, 'Llegamos tarde') && str_contains($m->body, 'Llegaremos a las 23:00') && str_contains($m->body, '/planning?reserva='.$r->id));

        // Siguiente pasada: solo lo nuevo, sin duplicar.
        $this->travel(5)->minutes();
        $reader->messages[] = $this->msg(13, 'lucia@example.test', 'Una cosa más');
        $this->in(fn () => $this->assertSame(1, app(Inbox::class)->sync(MailAccount::sole())));
        $this->assertSame([null, 12], $reader->calls);

        // En la ficha de la reserva y en Configuración → Correo → Recibidos.
        $this->getJson($this->url("/reservas/{$r->id}"))->assertJsonCount(2, 'received')->assertJsonPath('received.0.subject', 'Una cosa más');
        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p->where('mail.properties.0.unread', 3)->has('mail.properties.0.messages', 3));
        $id = $this->in(fn () => MailMessage::where('subject', 'Oferta')->value('id'));
        $this->put($this->url("/configuracion/correo/mensajes/{$id}/leido"), ['read' => true]);
        $this->in(fn () => $this->assertNotNull(MailMessage::find($id)->read_at));
    }

    public function test_un_buzon_que_falla_guarda_el_error(): void
    {
        $this->account()->assertSessionHasNoErrors();
        $this->app->instance(InboxReader::class, new class implements InboxReader
        {
            public function check(MailAccount $account): void
            {
                throw new \RuntimeException('Autenticación rechazada');
            }

            public function fetch(MailAccount $account, ?int $afterUid, int $days = 7): array
            {
                throw new \RuntimeException('Autenticación rechazada');
            }
        });
        $this->post($this->url("/configuracion/correo/{$this->a['property']->id}/probar-buzon"))->assertSessionHas('error');
        $this->in(fn () => $this->assertSame('Autenticación rechazada', MailAccount::sole()->imap_error));
        $this->artisan('mail:fetch')->assertSuccessful();
    }

    public function test_alertas_de_reserva_nueva_cancelacion_check_in_y_encuesta(): void
    {
        foreach (['new_reservation', 'cancellation', 'online_checkin', 'low_survey'] as $k) {
            $this->in(fn () => MailAlert::create(['property_id' => $this->a['property']->id, 'kind' => $k, 'enabled' => true, 'recipients' => 'equipo@pajar.test']));
        }
        $r = $this->book();
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo('equipo@pajar.test') && str_contains($m->subjectLine, 'Reserva nueva '.$r->code));

        $this->in(fn () => app(FrontDesk::class)->cancel($r->fresh(), 'Cambio de planes'));
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => str_contains($m->subjectLine, 'Cancelada '.$r->code));

        // Mientras se regenera la demo no se avisa.
        $before = Mail::sent(GuestMessageMail::class)->count();
        GuestEmails::muted(fn () => $this->book(['arrival' => '2027-02-10', 'departure' => '2027-02-12']));
        $this->assertSame($before, Mail::sent(GuestMessageMail::class)->count());

        // Una alerta desactivada no sale.
        $this->in(fn () => MailAlert::where('kind', 'new_reservation')->update(['enabled' => false]));
        $this->book(['arrival' => '2027-02-20', 'departure' => '2027-02-22']);
        $this->assertSame($before, Mail::sent(GuestMessageMail::class)->count());
    }

    public function test_el_lector_imap_real_da_un_error_legible_si_no_conecta(): void
    {
        $error = $this->in(function () {
            $account = new MailAccount(['email' => 'x@pajar.test', 'imap_host' => '127.0.0.1', 'imap_port' => 1, 'imap_encryption' => 'none', 'imap_folder' => 'INBOX']);
            $account->imap_password = 'x';
            try {
                (new \App\Modules\Mail\Inbox\ImapInboxReader)->check($account);
            } catch (\Exception $e) {
                return $e->getMessage();
            }

            return null;
        });
        $this->assertNotEmpty($error);
    }
}
