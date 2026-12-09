<?php

namespace Tests\Feature;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyAnswer;
use App\Modules\Surveys\Models\SurveyQuestion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Encuesta de satisfacción: preguntas configurables, email tras la salida y respuestas de 0 a 5. */
class SurveysTest extends TestCase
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

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    /** Reserva ya salida y encuesta enviada: devuelve [reserva, token]. */
    private function sent(): array
    {
        $this->in(fn () => GuestEmailRule::create(['property_id' => $this->a['property']->id, 'kind' => 'survey', 'enabled' => true, 'send_hour' => 10] + GuestEmails::DEFAULTS['survey']));
        $r = $this->in(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-04', 'departure' => '2027-02-06',
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@example.test',
        ]));
        $this->in(fn () => $r->forceFill(['status' => Reservation::CHECKED_OUT])->save());

        $due = fn (string $at) => $this->in(fn () => app(GuestEmails::class)->sendDue($this->a['property']->fresh(), CarbonImmutable::parse($at, 'Europe/Madrid')));
        $this->assertSame(0, $due('2027-02-06 12:00')); // el día de la salida, aún no
        $this->assertSame(1, $due('2027-02-07 10:00'));
        $this->assertSame(0, $due('2027-02-08 10:00')); // una sola vez

        $token = null;
        Mail::assertSent(GuestMessageMail::class, function (GuestMessageMail $m) use (&$token) {
            preg_match('#/encuesta/([A-Za-z0-9]{48})#', $m->body, $match);
            $token = $match[1] ?? null;

            return str_contains($m->subjectLine, '¿Cómo valoras tu estancia');
        });
        $this->assertNotNull($token);
        $this->travelTo('2027-02-07 11:00:00');

        return [$r, $token];
    }

    public function test_el_email_tras_la_salida_lleva_el_enlace_y_solo_se_guarda_su_hash(): void
    {
        [$r, $token] = $this->sent();
        $this->in(function () use ($r, $token) {
            $s = Survey::where('reservation_id', $r->id)->sole();
            $this->assertSame(hash('sha256', $token), $s->token_hash);
            $this->assertSame(0, DB::table('surveys')->where('token_hash', $token)->count());
        });

        // Página pública: sin datos personales más allá del nombre de pila; las 6 preguntas por defecto.
        $this->get($this->url("/encuesta/{$token}"))->assertOk()->assertInertia(fn (Assert $p) => $p->component('GuestSurvey')
            ->where('first_name', 'Lucía')->where('answered', false)->has('questions', 6)->where('questions.0.text', 'Limpieza')
            ->missing('holder_email'));
        // En inglés, el texto en inglés.
        $this->get($this->url("/encuesta/{$token}?lang=en"))->assertInertia(fn (Assert $p) => $p->where('questions.0.text', 'Cleanliness'));

        // Un token falso, de otro cliente o caducado no sirve.
        $this->get($this->url('/encuesta/'.str_repeat('x', 48)))->assertNotFound();
        $this->makeTenantWithData('b');
        $this->get($this->url("/encuesta/{$token}", 'b'))->assertNotFound();
        $this->travel(61)->days();
        $this->get($this->url("/encuesta/{$token}"))->assertNotFound();
    }

    public function test_el_huesped_contesta_una_sola_vez_y_puntua_todas(): void
    {
        [$r, $token] = $this->sent();
        $q = $this->in(fn () => SurveyQuestion::orderBy('sort')->get());
        $all = $q->mapWithKeys(fn ($x, $i) => [$x->id => [5, 4, 5, 3, 4, 5][$i]])->all();

        $this->post($this->url("/encuesta/{$token}"), ['scores' => array_slice($all, 0, 5, true)])->assertSessionHasErrors('scores');
        $this->post($this->url("/encuesta/{$token}"), ['scores' => [$q[0]->id => 6] + $all])->assertSessionHasErrors();
        $this->post($this->url("/encuesta/{$token}"), ['scores' => $all, 'comment' => '  Todo genial, volveremos.  '])->assertSessionHasNoErrors();

        $this->in(function () use ($r) {
            $s = Survey::where('reservation_id', $r->id)->sole();
            $this->assertSame(['4.33', 'Todo genial, volveremos.'], [(string) $s->score, $s->comment]);
            $this->assertSame(6, SurveyAnswer::where('survey_id', $s->id)->count());
        });
        // Ya contestada: no se puede repetir y la página da las gracias (con nota alta, invita a la reseña).
        $this->post($this->url("/encuesta/{$token}"), ['scores' => $all])->assertSessionHasErrors('scores');
        $this->in(fn () => $this->a['property']->forceFill(['review_url' => 'https://g.page/r/abc/review'])->save());
        $this->get($this->url("/encuesta/{$token}"))->assertInertia(fn (Assert $p) => $p->where('answered', true)->has('questions', 0)->where('review_url', 'https://g.page/r/abc/review'));

        // Reenviarla a mano no sale: ya contestó.
        $this->in(fn () => $this->assertSame('skipped', app(GuestEmails::class)->send($r->fresh(), 'survey', true)->status));
    }

    public function test_configurar_preguntas_y_ver_resultados(): void
    {
        [, $token] = $this->sent();
        $pid = $this->a['property']->id;
        $this->actingAs($this->a['user']);

        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p->has('surveys.properties.0.questions', 6)->where('surveys.properties.0.email_enabled', true));

        $this->post($this->url("/configuracion/encuestas/{$pid}/preguntas"), ['text' => ''])->assertSessionHasErrors('text');
        $this->post($this->url("/configuracion/encuestas/{$pid}/preguntas"), ['text' => 'Desayuno', 'text_en' => 'Breakfast'])->assertSessionHas('success');
        $qs = $this->in(fn () => SurveyQuestion::orderBy('sort')->get());
        $this->assertSame('Desayuno', $qs->last()->text);

        // Desactivar y borrar: dejan de preguntarse.
        $this->put($this->url("/configuracion/encuestas/{$pid}/preguntas/{$qs[3]->id}"), ['text' => 'Ubicación', 'active' => false])->assertSessionHas('success');
        $this->delete($this->url("/configuracion/encuestas/{$pid}/preguntas/{$qs[4]->id}"))->assertSessionHas('success');
        $ids = $qs->pluck('id')->except([4])->reverse()->values()->all();
        $this->put($this->url("/configuracion/encuestas/{$pid}/preguntas/orden"), ['ids' => $ids])->assertSessionHasNoErrors();

        auth()->logout();
        $this->get($this->url("/encuesta/{$token}"))->assertInertia(fn (Assert $p) => $p->has('questions', 5)->where('questions.0.text', 'Desayuno'));
        $active = $this->in(fn () => SurveyQuestion::where('active', true)->pluck('id'));
        $this->post($this->url("/encuesta/{$token}"), ['scores' => $active->mapWithKeys(fn ($id) => [$id => 2])->all(), 'comment' => 'Ruido por la noche'])->assertSessionHasNoErrors();

        $this->actingAs($this->a['user'])->getJson($this->url("/configuracion/encuestas/{$pid}/resultados?days=30"))->assertOk()
            ->assertJsonPath('sent', 1)->assertJsonPath('answered', 1)->assertJsonPath('average', 2)
            ->assertJsonCount(5, 'questions')->assertJsonPath('latest.0.comment', 'Ruido por la noche')->assertJsonPath('latest.0.holder', 'Lucía Martín');
        $this->getJson($this->url("/configuracion/encuestas/{$pid}/resultados?days=7"))->assertUnprocessable();

        // Una pregunta de otro alojamiento no se toca desde este.
        $other = $this->in(fn () => \App\Modules\Properties\Models\Property::create(['name' => 'Otro', 'legal_entity_id' => $this->a['property']->legal_entity_id]));
        $this->put($this->url("/configuracion/encuestas/{$other->id}/preguntas/{$qs[0]->id}"), ['text' => 'X'])->assertNotFound();
    }

    public function test_whatsapp_no_ofrece_la_encuesta(): void
    {
        $this->assertNotContains('survey', \App\Modules\WhatsApp\WhatsApp::KINDS);
        $this->in(fn () => $this->assertSame(0, GuestEmailLog::count()));
    }
}
