<?php

namespace Tests\Feature;

use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Channex\SimulatedChannex;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\Mail\Models\MailAlert;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Messaging\Models\ChannelMessage;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Mensajes: bandeja con WhatsApp, la mensajería de la OTA (Channex simulado) y email. */
class MessagingTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-01 10:00:00');
        config(['services.channex.api_key' => null]);
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function sim(): SimulatedChannex
    {
        return app(ChannexApi::class);
    }

    private function connect(): ChannelConnection
    {
        return $this->in(fn () => app(ChannelManager::class)->connect($this->a['property']));
    }

    private function book(array $data = []): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-04', 'departure' => '2027-02-06',
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@example.test',
        ]));
    }

    /** Reserva de Airbnb llegada por Channex. */
    private function airbnb(): Reservation
    {
        $r = $this->book(['channel' => 'airbnb', 'holder_name' => 'John Miller', 'holder_email' => 'john@example.test', 'arrival' => '2027-02-10', 'departure' => '2027-02-12']);
        $this->in(fn () => $r->forceFill(['channel_booking_id' => 'bk-123:0'])->save());

        return $r;
    }

    public function test_la_bandeja_une_los_canales_y_marca_leido_al_abrir(): void
    {
        $this->connect();
        $r = $this->airbnb();
        $l = $this->book();
        $this->sim()->addMessage('bk-123', 'guest', 'What is the wifi password?', now()->subMinutes(5)->toIso8601String());
        $this->in(function () use ($l) {
            WhatsAppMessage::create(['property_id' => $l->property_id, 'reservation_id' => $l->id, 'direction' => 'in', 'phone' => '34612345678', 'body' => 'Llegamos tarde', 'status' => 'received']);
            MailMessage::create(['property_id' => $l->property_id, 'message_id' => 'm1', 'from_email' => 'lucia@example.test', 'subject' => 'Parking', 'body' => '¿Hay parking?', 'received_at' => now()->subHour(), 'reservation_id' => $l->id]);
        });

        $this->actingAs($this->a['user']);
        $this->get($this->url('/mensajes'))->assertInertia(fn (Assert $p) => $p->component('Messages')
            ->has('conversations', 1)->where('conversations.0.reservation_id', $l->id)
            ->where('conversations.0.unread', 2)->where('conversations.0.channels', ['whatsapp', 'email'])
            ->where('messages_unread', 2));

        // Al abrir la de Airbnb se traen sus mensajes de Channex.
        $this->get($this->url("/mensajes?r={$r->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('current.thread.0.body', 'What is the wifi password?')->where('current.thread.0.channel', 'ota')
            ->where('current.channels.ota.ready', true)->where('current.channels.whatsapp.ready', false)
            ->has('conversations', 2)->where('messages_unread', 2));
        $this->get($this->url("/mensajes?r={$l->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('current.thread', 2)->where('current.thread.0.channel', 'email')->where('messages_unread', 0));
        $this->get($this->url('/mensajes?sin_leer=1'))->assertInertia(fn (Assert $p) => $p->has('conversations', 0));
        $this->get($this->url('/mensajes?q=john'))->assertInertia(fn (Assert $p) => $p->has('conversations', 1)->where('conversations.0.holder', 'John Miller'));

        $this->post($this->url("/mensajes/{$l->id}/no-leido"))->assertRedirect('/mensajes');
        $this->get($this->url('/mensajes'))->assertInertia(fn (Assert $p) => $p->where('messages_unread', 2));
    }

    public function test_contestar_por_la_ota_y_por_email(): void
    {
        $this->connect();
        $r = $this->airbnb();
        $this->actingAs($this->a['user']);

        $this->post($this->url("/mensajes/{$r->id}"), ['channel' => 'ota', 'text' => 'La wifi es Kaku2027'])->assertSessionHas('success');
        $this->assertSame(['property', 'La wifi es Kaku2027'], [$this->sim()->bookingMessages('bk-123')[0]['sender'], $this->sim()->bookingMessages('bk-123')[0]['body']]);
        $this->in(function () {
            $m = ChannelMessage::sole();
            $this->assertSame(['out', 'sent', 'bk-123', $this->a['user']->id], [$m->direction, $m->status, $m->booking_id, $m->user_id]);
            $this->assertStringNotContainsString('Kaku2027', DB::table('channel_messages')->value('body')); // cifrado
        });
        // Al volver a leer de Channex no se duplica.
        $this->in(fn () => app(\App\Modules\Messaging\Messaging::class)->pullOta($r->fresh(), force: true));
        $this->in(fn () => $this->assertSame(1, ChannelMessage::count()));

        $this->post($this->url("/mensajes/{$r->id}"), ['channel' => 'email', 'text' => "Hola John,\nte esperamos.", 'subject' => ''])->assertSessionHas('success');
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo('john@example.test') && str_contains($m->subjectLine, $r->code) && str_contains($m->body, 'te esperamos'));
        $this->in(fn () => $this->assertSame(['out', $r->id], [MailMessage::sole()->direction, MailMessage::sole()->reservation_id]));

        // Sin WhatsApp configurado no sale, y se explica.
        $this->post($this->url("/mensajes/{$r->id}"), ['channel' => 'whatsapp', 'text' => 'Hola'])->assertSessionHas('error');
        $this->post($this->url("/mensajes/{$r->id}"), ['channel' => 'fax', 'text' => 'Hola'])->assertSessionHasErrors('channel');

        // Una reserva directa no tiene mensajería de OTA.
        $d = $this->book(['arrival' => '2027-02-20', 'departure' => '2027-02-22']);
        $this->post($this->url("/mensajes/{$d->id}"), ['channel' => 'ota', 'text' => 'Hola'])->assertSessionHas('error');
        // Los emails enviados no aparecen como recibidos en Correo.
        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p->where('mail.properties.0.unread', 0)->has('mail.properties.0.messages', 0));
    }

    public function test_el_webhook_de_mensaje_trae_la_conversacion_y_avisa(): void
    {
        $c = $this->connect();
        $r = $this->airbnb();
        $this->in(fn () => MailAlert::create(['property_id' => $r->property_id, 'kind' => 'guest_reply', 'enabled' => true, 'recipients' => 'recepcion@a.test']));
        config(['services.channex.webhook_secret' => 'secreto']);
        $this->sim()->addMessage('bk-123', 'guest', 'Mensaje antiguo', now()->subDays(5)->toIso8601String());
        $this->sim()->addMessage('bk-123', 'guest', '¿Podemos dejar las maletas antes?');

        $this->postJson('/directory/webhooks/channex', ['event' => 'message', 'property_id' => $c->channex_property_id, 'payload' => ['booking_id' => 'bk-123', 'message' => 'x']], ['X-Channex-Secret' => 'secreto'])
            ->assertOk()->assertJsonPath('messages', 1);
        $this->in(fn () => $this->assertSame(2, ChannelMessage::where('direction', 'in')->whereNull('read_at')->count()));
        // Solo avisa de lo reciente.
        Mail::assertSent(GuestMessageMail::class, 1);
        Mail::assertSent(GuestMessageMail::class, fn (GuestMessageMail $m) => $m->hasTo('recepcion@a.test') && str_contains($m->body, 'maletas'));
    }

    public function test_otro_alojamiento_sin_acceso_no_se_ve(): void
    {
        $b = $this->makeTenantWithData('b');
        $r = $this->book();
        $this->actingAs($b['user'])->get("http://b.pms.test/mensajes?r={$r->id}")->assertNotFound();
        $this->post("http://b.pms.test/mensajes/{$r->id}", ['channel' => 'email', 'text' => 'x'])->assertNotFound();
    }
}
