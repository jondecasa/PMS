<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppAccount;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppTemplate;
use App\Modules\WhatsApp\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** WhatsApp al huésped: número, plantillas, envío automático y manual, webhook y respuestas. */
class WhatsAppTest extends TestCase
{
    private array $a;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-01 09:00:00');
        config(['services.whatsapp.base_url' => 'https://graph.test/v21.0', 'services.whatsapp.app_secret' => 'app-secret', 'services.whatsapp.verify_token' => 'verifica']);
        Http::fake([
            'graph.test/v21.0/1234567890/messages' => function () {
                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.'.(++$this->sent)]]]);
            },
            'graph.test/v21.0/1234567890*' => Http::response(['display_phone_number' => '+34 600 11 22 33', 'verified_name' => 'Alojamiento a']),
            'graph.test/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 401),
        ]);
        $this->a = $this->makeTenantWithData('a');
        $this->directory($this->a['tenant']->id, 'a');
    }

    /** El cliente en el directorio (el webhook se enruta por él). */
    private function directory(string $id, string $slug): void
    {
        if (! Cell::find(config('cells.id'))) {
            Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        }
        DirectoryTenant::create(['id' => $id, 'slug' => $slug, 'name' => strtoupper($slug), 'cell_id' => config('cells.id')]);
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function connect(): void
    {
        $this->actingAs($this->a['user']);
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}"), ['phone_number_id' => '1234567890', 'access_token' => 'EAAG-token'])
            ->assertSessionHas('success');
    }

    private function template(string $kind, array $params, bool $enabled = true): void
    {
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}/{$kind}"), ['enabled' => $enabled, 'name' => "kaku_{$kind}", 'params' => $params])
            ->assertSessionHas('success');
    }

    private function book(array $data = []): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-04', 'departure' => '2027-02-06',
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@example.test', 'holder_phone' => '612 34 56 78',
        ]));
    }

    private function signed(array $payload): \Illuminate\Testing\TestResponse
    {
        $json = json_encode($payload);

        return $this->call('POST', 'http://pms.test/directory/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'app-secret'),
        ], $json);
    }

    private function hook(array $value): \Illuminate\Testing\TestResponse
    {
        return $this->signed(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '1234567890']] + $value]]]]]);
    }

    public function test_telefonos_en_formato_internacional(): void
    {
        $this->assertSame('34612345678', WhatsApp::normalize('612 34 56 78'));
        $this->assertSame('34612345678', WhatsApp::normalize('+34 612-345-678'));
        $this->assertSame('34612345678', WhatsApp::normalize('0034612345678'));
        $this->assertSame('34612345678', WhatsApp::normalize('34612345678'));
        $this->assertSame('447700900123', WhatsApp::normalize('07700 900123', 'GB'));
        $this->assertSame('393471234567', WhatsApp::normalize('347 123 4567', 'IT'));
        $this->assertNull(WhatsApp::normalize('123'));
        $this->assertNull(WhatsApp::normalize(null));
    }

    public function test_conectar_el_numero_comprueba_con_meta_y_lo_apunta_en_el_directorio(): void
    {
        $this->actingAs($this->a['user']);
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}"), ['phone_number_id' => '999', 'access_token' => 'malo'])
            ->assertSessionHasErrors('phone_number_id'); // pocas cifras
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}"), ['phone_number_id' => '5555555', 'access_token' => 'malo'])
            ->assertSessionHasErrors('access_token');

        $this->connect();
        $account = $this->in(fn () => WhatsAppAccount::sole());
        $this->assertSame('EAAG-token', $this->in(fn () => $account->access_token));
        $this->assertSame('+34 600 11 22 33', $account->display_phone);
        $this->assertNotSame('EAAG-token', DB::table('whatsapp_accounts')->value('access_token')); // cifrado
        $this->assertSame($this->a['tenant']->id, DB::connection('directory')->table('whatsapp_numbers')->where('phone_number_id', '1234567890')->value('tenant_id'));

        // Se puede guardar sin volver a escribir el token.
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}"), ['phone_number_id' => '1234567890', 'active' => true])->assertSessionHas('success');

        $this->get($this->url('/configuracion'))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('whatsapp.properties.0.account.phone_number_id', '1234567890')
            ->missing('whatsapp.properties.0.account.access_token'));

        // Otro cliente no puede usar el mismo número.
        $b = $this->makeTenantWithData('b');
        $this->directory($b['tenant']->id, 'b');
        $this->actingAs($b['user']);
        $this->put("http://b.pms.test/configuracion/whatsapp/{$b['property']->id}", ['phone_number_id' => '1234567890', 'access_token' => 'otro'])
            ->assertSessionHasErrors('phone_number_id');
    }

    public function test_plantilla_con_marcadores_y_envio_manual(): void
    {
        $this->connect();
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}/reminder"), ['name' => 'Recordatorio Kaku', 'params' => []])
            ->assertSessionHasErrors('name');
        $this->put($this->url("/configuracion/whatsapp/{$this->a['property']->id}/reminder"), ['name' => 'kaku_reminder', 'params' => ['nombre', 'inventado']])
            ->assertSessionHasErrors('params.1');
        $this->template('reminder', ['nombre', 'llegada', 'enlace_checkin'], enabled: false);

        $r = $this->book();
        $this->post($this->url("/reservas/{$r->id}/whatsapp"), ['kind' => 'reminder'])->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $req) => $req->url() === 'https://graph.test/v21.0/1234567890/messages'
            && $req->hasHeader('Authorization', 'Bearer EAAG-token')
            && $req['to'] === '34612345678'
            && $req['template']['name'] === 'kaku_reminder'
            && $req['template']['language']['code'] === 'es'
            && $req['template']['components'][0]['parameters'][0]['text'] === 'Lucía'
            && $req['template']['components'][0]['parameters'][1]['text'] === 'jueves 4 de febrero de 2027'
            && str_contains($req['template']['components'][0]['parameters'][2]['text'], '/checkin/'));
        $msg = $this->in(fn () => WhatsAppMessage::sole());
        $this->assertSame(['out', 'sent', 'wamid.1', true], [$msg->direction, $msg->status, $msg->wa_id, $msg->manual]);
        $this->assertNotNull($this->in(fn () => $r->fresh()->checkin_link_sent_at));

        // Sin plantilla para ese tipo, no sale nada.
        $this->post($this->url("/reservas/{$r->id}/whatsapp"), ['kind' => 'review'])->assertSessionHas('error');

        // En la ficha de la reserva.
        $this->getJson($this->url("/reservas/{$r->id}"))->assertJsonPath('whatsapp.phone', '34612345678')
            ->assertJsonPath('whatsapp.configured', true)->assertJsonPath('whatsapp.window_open', false)
            ->assertJsonPath('whatsapp.messages.0.kind', 'reminder');
    }

    public function test_automaticos_con_el_horario_de_los_emails(): void
    {
        $this->connect();
        $this->template('confirmation', ['nombre', 'codigo']);
        $this->template('arrival', ['nombre', 'direccion']);

        // Confirmación al crear (directa sí, Booking no: como el email).
        $r = $this->book();
        $this->book(['unit_id' => $this->a['units'][0]->id, 'channel' => 'booking', 'total' => '200']);
        $this->assertSame(1, $this->in(fn () => WhatsAppMessage::where('kind', 'confirmation')->count()));
        Http::assertSent(fn (HttpRequest $req) => ($req['template']['name'] ?? null) === 'kaku_confirmation' && $req['template']['components'][0]['parameters'][1]['text'] === $r->code);

        // Llegada: con los días y la hora del email de llegada (1 día antes, 10:00), aunque el email esté desactivado.
        $this->in(fn () => GuestEmailRule::create(['property_id' => $this->a['property']->id, 'kind' => 'arrival', 'enabled' => false, 'send_hour' => 10] + GuestEmails::DEFAULTS['arrival']));
        $due = fn (string $at) => $this->in(fn () => app(WhatsApp::class)->sendDue($this->a['property']->fresh(), CarbonImmutable::parse($at, 'Europe/Madrid')));
        $this->assertSame(0, $due('2027-02-03 09:00'));
        $this->assertSame(2, $due('2027-02-03 10:00')); // la directa y la de Booking (las llegadas van también a canales)
        $this->assertSame(0, $due('2027-02-03 11:00')); // no se repite
        $this->artisan('guest-emails:send')->assertSuccessful();
        $this->assertSame(2, $this->in(fn () => WhatsAppMessage::where('kind', 'arrival')->count()));

        // Sin móvil, nada.
        $this->in(fn () => $r->fresh()->update(['holder_phone' => null]));
        $this->assertSame(0, $due('2027-02-03 12:00'));
    }

    public function test_webhook_estados_respuestas_y_ventana_de_24_horas(): void
    {
        $this->connect();
        $this->template('confirmation', ['nombre']);
        $r = $this->book();

        // Firma mal: fuera.
        $this->call('POST', 'http://pms.test/directory/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=mal'], '{}')
            ->assertStatus(401);
        // Verificación al darlo de alta en Meta.
        $this->get('http://pms.test/directory/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verifica&hub.challenge=abc123')->assertOk()->assertSeeText('abc123');
        $this->get('http://pms.test/directory/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=otro&hub.challenge=abc123')->assertForbidden();

        // Entregado y leído; un aviso atrasado de «enviado» no lo hace retroceder.
        $this->hook(['statuses' => [['id' => 'wamid.1', 'status' => 'delivered'], ['id' => 'wamid.1', 'status' => 'read'], ['id' => 'wamid.1', 'status' => 'sent']]])->assertOk()->assertJsonPath('handled', 1);
        $this->assertSame('read', $this->in(fn () => WhatsAppMessage::where('wa_id', 'wamid.1')->value('status')));

        // Sin respuesta del huésped no se puede escribir texto libre.
        $this->post($this->url("/reservas/{$r->id}/whatsapp/respuesta"), ['text' => 'Hola'])->assertSessionHas('error');

        // Contesta: queda en su reserva y se abre la ventana de 24 horas.
        $this->hook(['contacts' => [['wa_id' => '34612345678']], 'messages' => [['from' => '34612345678', 'id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => '¿Puedo llegar a las 22:00?']]]])->assertOk();
        $this->hook(['messages' => [['from' => '34612345678', 'id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => '¿Puedo llegar a las 22:00?']]]]); // repetido
        $in = $this->in(fn () => WhatsAppMessage::where('direction', 'in')->sole());
        $this->assertSame([$r->id, 'received', '¿Puedo llegar a las 22:00?'], [$in->reservation_id, $in->status, $in->body]);

        $this->post($this->url("/reservas/{$r->id}/whatsapp/respuesta"), ['text' => 'Sí, te esperamos.'])->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $req) => ($req['type'] ?? null) === 'text' && $req['text']['body'] === 'Sí, te esperamos.');

        // Pasadas 24 horas, otra vez solo plantillas.
        $this->travel(25)->hours();
        $this->post($this->url("/reservas/{$r->id}/whatsapp/respuesta"), ['text' => '¿Todo bien?'])->assertSessionHas('error');

        // Un fallo de entrega se apunta con el motivo.
        $this->hook(['statuses' => [['id' => 'wamid.2', 'status' => 'failed', 'errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'error_data' => ['details' => 'More than 24 hours have passed']]]]]]);
        $failed = $this->in(fn () => WhatsAppMessage::where('wa_id', 'wamid.2')->sole());
        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('More than 24 hours', $failed->error);

        // Un número de otro sitio se ignora sin error.
        $this->signed(['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '000'], 'messages' => [['from' => '1', 'id' => 'x', 'type' => 'text', 'text' => ['body' => 'hola']]]]]]]]])
            ->assertOk()->assertJsonPath('handled', 0);
    }

    public function test_enlace_wa_me_sin_api(): void
    {
        $this->actingAs($this->a['user']);
        $r = $this->book();
        $res = $this->getJson($this->url("/reservas/{$r->id}/whatsapp/enlace?kind=confirmation"))->assertOk();
        $this->assertStringStartsWith('https://wa.me/34612345678?text=', $res->json('url'));
        $this->assertStringContainsString(rawurlencode('Hola, Lucía:'), $res->json('url'));

        // Sin API, enviar plantilla no sale y se explica.
        $this->post($this->url("/reservas/{$r->id}/whatsapp"), ['kind' => 'confirmation'])->assertSessionHas('error');

        $this->in(fn () => $r->fresh()->update(['holder_phone' => null]));
        $this->getJson($this->url("/reservas/{$r->id}/whatsapp/enlace?kind=confirmation"))->assertStatus(422);
    }
}
