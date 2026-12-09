<?php

namespace Tests\Feature;

use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Unidades libres en unas fechas, para el alta de reservas. */
class AvailabilityTest extends TestCase
{
    public function test_solo_las_unidades_libres_en_esas_fechas(): void
    {
        $a = $this->makeTenantWithData('a'); // A1 ocupada del 1 al 4 de marzo de 2027; A2 libre
        [$a1, $a2] = [$a['units'][0]->id, $a['units'][1]->id];
        $this->actingAs($a['user']);
        $free = fn (string $from, string $to) => $this->getJson("http://a.pms.test/unidades-libres?arrival={$from}&departure={$to}")->assertOk()->json('free');

        $this->assertSame([$a2], $free('2027-03-02', '2027-03-05'));
        $this->assertEqualsCanonicalizing([$a1, $a2], $free('2027-03-04', '2027-03-06')); // el día de salida ya está libre
        $this->assertEqualsCanonicalizing([$a1, $a2], $free('2027-02-27', '2027-03-01'));

        // Mantenimiento y reservas canceladas.
        $this->ctx()->run($a['tenant'], function () use ($a) {
            $a['units'][1]->update(['maintenance' => true]);
            Reservation::whereKey($a['reservation']->id)->update(['status' => Reservation::CANCELLED]);
        });
        $this->assertSame([$a1], $free('2027-03-02', '2027-03-05'));

        $this->getJson('http://a.pms.test/unidades-libres?arrival=2027-03-05&departure=2027-03-05')->assertUnprocessable();

        // Otra empresa no ve las de esta.
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user']);
        $other = $this->getJson('http://b.pms.test/unidades-libres?arrival=2027-05-01&departure=2027-05-02')->json('free');
        $this->assertEmpty(array_intersect([$a1, $a2], $other));
    }
}
