<?php

namespace Tests\Feature;

use App\Modules\IneSurvey\IneSurvey;
use App\Modules\IneSurvey\Nuts;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Encuesta de Ocupación Hotelera del INE: residencias, habitaciones, precios y XML válido. */
class IneSurveyTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-04-05 12:00:00');
        $this->a = $this->makeTenantWithData('a');
        $this->actingAs($this->a['user']);
        $this->in(function () {
            LegalEntity::whereKey($this->a['property']->legal_entity_id)->update(['postal_code' => '28013', 'city' => 'Madrid', 'tax_id' => 'ESB12345678']);
            $this->a['property']->forceFill(['address' => 'Calle Mayor 1', 'city' => 'Madrid', 'province' => 'Madrid', 'type' => 'hotel'])->save();
            // La reserva de ejemplo: 2 adultos del 1 al 4 de marzo en A1 (doble), ya terminada.
            $this->a['reservation']->forceFill(['adults' => 2, 'children' => 0, 'status' => Reservation::CHECKED_OUT, 'channel' => 'direct', 'total' => 330, 'nightly' => null])->save();
        });
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function settings(array $over = []): void
    {
        $this->put($this->url('/informes/ine/'.$this->a['property']->id), $over + [
            'type' => 'Hoteles', 'category' => 'H3', 'registry' => 'HM-1234', 'postal_code' => '28013', 'municipality' => 'Madrid',
            'phone' => '910 000 000', 'address' => 'Calle Mayor 1', 'url' => 'https://hotel.example', 'beds' => null,
            'staff_unpaid' => 0, 'staff_fixed' => 3, 'staff_temporary' => 1,
        ])->assertSessionHas('success');
    }

    private function guest(Reservation $r, string $country, ?string $postal = null, ?string $municipality = null, bool $holder = false): void
    {
        $this->in(fn () => Guest::create([
            'reservation_id' => $r->id, 'is_holder' => $holder, 'first_name' => 'Ana', 'last_name' => 'Pérez',
            'document_type' => 'PAS', 'document_number' => 'X1', 'nationality' => $country, 'country' => $country,
            'postal_code' => $postal, 'municipality_code' => $municipality, 'birth_date' => '1980-01-01', 'sex' => 'F',
        ]));
    }

    private function stay(int $unit, string $arrival, string $departure, int $adults, string $channel, string $status = Reservation::CHECKED_OUT, float $total = 200): Reservation
    {
        return $this->in(function () use ($unit, $arrival, $departure, $adults, $channel, $status, $total) {
            $r = app(CreateReservation::class)->handle([
                'unit_id' => $this->a['units'][$unit]->id, 'arrival' => $arrival, 'departure' => $departure,
                'holder_name' => 'Huésped', 'adults' => $adults,
            ]);
            $r->forceFill(['status' => $status, 'channel' => $channel, 'total' => $total, 'nightly' => null])->save();

            return $r;
        });
    }

    private function build(): array
    {
        return $this->in(fn () => app(IneSurvey::class)->build(Property::find($this->a['property']->id), 2027, 3));
    }

    public function test_nuts_por_provincia_e_isla(): void
    {
        $this->assertSame('ES300', Nuts::fromAddress('28079', null));
        $this->assertSame('ES511', Nuts::fromAddress(null, '08001'));
        $this->assertSame('ES533', Nuts::fromAddress('07032', '07701'));   // Maó (Menorca)
        $this->assertSame('ES532', Nuts::fromAddress('07040', null));      // Palma, sin CP: Mallorca
        $this->assertSame('ES708', Nuts::fromAddress(null, '35500'));      // Arrecife (Lanzarote)
        $this->assertSame('ES706', Nuts::fromAddress(null, '38800'));      // La Gomera
        $this->assertSame('ES709', Nuts::fromAddress(null, '38001'));
        $this->assertNull(Nuts::fromAddress(null, null));
    }

    public function test_residencias_habitaciones_precios_y_xml_valido(): void
    {
        $this->settings();
        // Ejemplo: una residente en Madrid y un francés.
        $this->guest($this->a['reservation'], 'ES', '28013', '28079', true);
        $this->guest($this->a['reservation'], 'FR', '75001');
        // Llegó en febrero y sale el 2 de marzo: una persona de La Gomera en A2 (doble, uso individual).
        $this->guest($this->stay(1, '2027-02-27', '2027-03-02', 1, 'booking', total: 300), 'ES', '38800', null, true);
        // Grupo sin huéspedes registrados: residencia desconocida → provincia del establecimiento.
        $group = $this->stay(1, '2027-03-10', '2027-03-12', 2, 'other', total: 220);
        // Confirmada que no llegó a entrar: cuenta, pero avisa.
        $this->stay(0, '2027-03-20', '2027-03-21', 1, 'web', Reservation::CONFIRMED, 110);

        $d = $this->build();
        $this->assertSame([], $d['issues']);

        $by = collect($d['residences'])->keyBy('code');
        $this->assertSame(['ES300', 'ES706', 'FRA'], $by->keys()->sort()->values()->all());
        $this->assertSame('province', $by['ES706']['kind']);
        $this->assertSame('country', $by['FRA']['kind']);
        // Madrid: la del ejemplo (1) + el grupo (2) + la confirmada (1).
        $this->assertSame(4, $by['ES300']['entries']);
        $this->assertSame(3 + 4 + 1, $by['ES300']['nights']);
        // La Gomera: no entra en marzo, sale el día 2 y pernocta la noche del 1.
        $this->assertSame(0, $by['ES706']['entries']);
        $this->assertSame([['day' => 1, 'entries' => 0, 'exits' => 0, 'nights' => 1], ['day' => 2, 'entries' => 0, 'exits' => 1, 'nights' => 0]], $by['ES706']['days']);
        $this->assertSame(3, $d['totals']['unknown']); // el grupo (2) y la confirmada (1), sin huéspedes registrados
        $this->assertSame(1, $d['totals']['pending_arrivals']);

        // Reglas del INE: pernoctaciones de cada día = las del anterior + entradas − salidas.
        foreach ($d['residences'] as $r) {
            $days = collect($r['days'])->keyBy('day');
            $prev = 0;
            for ($day = 1; $day <= 31; $day++) {
                $row = $days[$day] ?? ['entries' => 0, 'exits' => 0, 'nights' => 0];
                if ($day > 1) {
                    $this->assertSame($prev + $row['entries'] - $row['exits'], $row['nights'], "{$r['code']} día {$day}");
                }
                $this->assertGreaterThanOrEqual($row['entries'], $row['nights']);
                $prev = $row['nights'];
            }
        }

        // Día 1: A1 con dos personas (doble uso doble) y A2 con una (doble uso individual).
        $rooms = collect($d['rooms'])->keyBy('day');
        $this->assertSame(['day' => 1, 'extra_beds' => 0, 'double_double' => 1, 'double_single' => 1, 'other' => 0], $rooms[1]);
        $this->assertSame(1, $rooms[10]['double_double']);

        // Precios sin IVA: particulares 330/3 noches → 100 € sin el 10 %.
        $seg = $d['prices']['segments'];
        $this->assertSame('100.00', $seg['particulares']['adr']);
        $this->assertSame('90.91', $seg['agencia_online']['adr']); // 300 € / 3 noches (solo una en marzo)
        $this->assertEqualsWithDelta(100, array_sum(array_map('floatval', array_column($seg, 'pct'))), 0.001);
        $this->assertSame('0.00', $seg['empresas']['pct']);

        // El XML cumple el esquema oficial y lleva los códigos del INE.
        $xml = $this->in(fn () => app(IneSurvey::class)->xml($d));
        $this->assertSame([], app(IneSurvey::class)->schemaErrors($xml));
        $this->assertStringContainsString('<ID_PAIS>FRA</ID_PAIS>', $xml);
        $this->assertStringContainsString('<ID_PROVINCIA_ISLA>ES706</ID_PROVINCIA_ISLA>', $xml);
        $this->assertStringContainsString('<CATEGORIA>H3</CATEGORIA>', $xml);
        $this->assertStringContainsString('<PERSONAL_REMUNERADO_FIJO>3</PERSONAL_REMUNERADO_FIJO>', $xml);
        $this->assertStringContainsString('encoding="ISO-8859-1"', $xml);
    }

    public function test_mes_sin_viajeros_tambien_es_valido(): void
    {
        $this->settings();
        $d = $this->in(fn () => app(IneSurvey::class)->build(Property::find($this->a['property']->id), 2027, 1));
        $this->assertSame([], $d['issues']);
        $this->assertSame([], $d['residences']);
        $this->assertSame([], app(IneSurvey::class)->schemaErrors(app(IneSurvey::class)->xml($d)));
    }

    public function test_pantalla_descarga_y_datos_que_faltan(): void
    {
        // Sin teléfono ni categoría no se puede enviar.
        $this->get($this->url('/informes?report=ine&from=2027-03-01'))
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Reports')
                ->where('data.property', $this->a['property']->id)
                ->where('data.survey.month', '2027-03')
                ->where('data.survey.issues', fn ($i) => collect($i)->contains(fn ($t) => str_contains($t, 'teléfono'))));
        $this->get($this->url('/informes/ine/'.$this->a['property']->id.'.xml?month=2027-03'))->assertStatus(422);

        // La categoría tiene que ser del tipo.
        $this->put($this->url('/informes/ine/'.$this->a['property']->id), ['type' => 'Hostales', 'category' => 'H3', 'postal_code' => '28013', 'municipality' => 'Madrid', 'phone' => '910000000', 'address' => 'Calle Mayor 1'])
            ->assertSessionHasErrors('category');

        $this->settings();
        $res = $this->get($this->url('/informes/ine/'.$this->a['property']->id.'.xml?month=2027-03'))->assertOk();
        $this->assertStringContainsString('EOH_HM1234_2027_03.xml', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('<MES>03</MES>', $res->getContent());

        $this->get($this->url('/informes/ine.csv?from=2027-03-01&to=2027-03-31'))->assertOk();
    }
}
