<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Models\User;
use App\Modules\Billing\Exceptions\SubscriptionBlocked;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\MoveReservation;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Impago de la suscripción: un mes de gracia con aviso y, después, reservas bloqueadas. */
class SubscriptionSuspensionTest extends TestCase
{
    private array $a;
    private DirectoryTenant $entry;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        $this->a = $this->makeTenantWithData('a');
        $this->entry = DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'Hotel A', 'cell_id' => config('cells.id'), 'price_list' => '2026-12-v2']);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function pastDue(int $days): void
    {
        $this->entry->forceFill(['billing_status' => 'past_due', 'past_due_since' => now()->subDays($days)])->save();
    }

    private function newReservation(): array
    {
        return ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-05-01', 'departure' => '2027-05-03', 'holder_name' => 'Nueva Reserva', 'adults' => 2, 'channel' => 'direct'];
    }

    private function reservations(): int
    {
        return $this->ctx()->run($this->a['tenant'], fn () => Reservation::count());
    }

    public function test_al_dia_no_hay_aviso_ni_bloqueo(): void
    {
        $this->actingAs($this->a['user'])->get($this->url('/today'))->assertInertia(fn (Assert $p) => $p->where('billing_alert', null));
    }

    public function test_en_el_mes_de_gracia_hay_aviso_para_todos_y_se_puede_reservar(): void
    {
        $this->pastDue(10);
        $deadline = now()->subDays(10)->addMonthNoOverflow()->toDateString();

        $this->actingAs($this->a['user'])->get($this->url('/today'))->assertInertia(fn (Assert $p) => $p
            ->where('billing_alert.blocked', false)->where('billing_alert.blocks_at', $deadline)->where('billing_alert.can_fix', true));

        // También lo ve el resto del equipo, que no puede pagar: se le pide avisar al propietario.
        $staff = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'Recepción 2', 'email' => 'r2@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($staff)->get($this->url('/today'))->assertInertia(fn (Assert $p) => $p->where('billing_alert.can_fix', false));

        $before = $this->reservations();
        $this->actingAs($this->a['user'])->post($this->url('/reservations'), $this->newReservation())->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame($before + 1, $this->reservations());
    }

    public function test_pasado_el_mes_se_bloquean_reservas_nuevas_y_movimientos(): void
    {
        $this->pastDue(32);
        $r = $this->a['reservation'];

        $this->actingAs($this->a['user'])->get($this->url('/today'))->assertInertia(fn (Assert $p) => $p->where('billing_alert.blocked', true));

        // Recepción: ni alta ni mover.
        $before = $this->reservations();
        $this->post($this->url('/reservations'), $this->newReservation())->assertRedirect()->assertSessionHas('error');
        // Tampoco tecleando a mano una reserva «de Booking»: solo entra lo que importa el channel manager.
        $this->post($this->url('/reservations'), ['channel' => 'booking'] + $this->newReservation())->assertSessionHas('error');
        $this->assertSame($before, $this->reservations());
        $this->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $r->unit_id, 'arrival' => '2027-03-02', 'departure' => '2027-03-05'])->assertSessionHas('error');
        $this->assertSame('2027-03-01', $this->ctx()->run($this->a['tenant'], fn () => $r->fresh()->arrival->toDateString()));

        // API: 402 con un código reconocible.
        $h = ['X-Tenant' => 'a', 'Authorization' => 'Bearer '.$this->tokenFor($this->a['user'], $this->a['tenant'])];
        $this->postJson('/api/reservations', $this->newReservation(), $h)->assertStatus(402)->assertJsonPath('code', 'subscription_blocked');
        $this->patchJson("/api/reservations/{$r->id}/move", ['unit_id' => $r->unit_id, 'arrival' => '2027-03-02', 'departure' => '2027-03-05'], $h)->assertStatus(402);

        $this->ctx()->run($this->a['tenant'], function () use ($r) {
            // La web propia (motor de reservas) tampoco.
            try {
                app(CreateReservation::class)->handle(['channel' => 'web'] + $this->newReservation());
                $this->fail('La web propia no debería poder reservar.');
            } catch (SubscriptionBlocked) {
            }

            // Lo que llega de las OTA sí entra: el huésped ya tiene la reserva confirmada en el canal.
            $ota = app(CreateReservation::class)->handle(['channel' => 'booking', 'total' => '200.00', 'from_channel' => true] + $this->newReservation());
            $this->assertSame('booking', $ota->channel);
            $moved = app(MoveReservation::class)->handle($ota, $ota->unit_id, '2027-05-02', '2027-05-04', fromChannel: true);
            $this->assertSame('2027-05-02', $moved->arrival->toDateString());
        });

        // Pagado: se levanta al momento.
        $this->entry->forceFill(['billing_status' => 'active', 'past_due_since' => null])->save();
        $this->post($this->url('/reservations'), ['arrival' => '2027-06-01', 'departure' => '2027-06-03'] + $this->newReservation())->assertSessionMissing('error');
        $this->get($this->url('/today'))->assertInertia(fn (Assert $p) => $p->where('billing_alert', null));
    }
}
