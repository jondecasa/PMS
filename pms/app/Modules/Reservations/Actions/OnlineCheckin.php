<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Products\Models\Product;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Mail\CheckinLinkMail;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Check-in online: el huésped recibe un enlace secreto y registra sus datos
 * antes de llegar. En recepción solo se revisa y se entrega la llave.
 *
 * Seguridad del enlace:
 *  - Token aleatorio de 48 caracteres; en la base de datos solo su SHA-256.
 *  - Vive en el subdominio del alojamiento y se busca filtrado por cliente.
 *  - Caduca con la fecha de salida; generar uno nuevo invalida el anterior.
 *  - La página nunca muestra datos personales guardados: solo permite enviarlos.
 *
 * Además de registrarse, el huésped puede añadir extras y pagar lo pendiente,
 * así al llegar solo recoge la llave.
 */
class OnlineCheckin
{
    public function __construct(private FrontDesk $desk, private TenantContext $context, private Folio $folio) {}

    /**
     * Extras que el huésped puede añadir antes de llegar: los del catálogo que
     * se venden en la web y que aún no lleva su ficha.
     *
     * @return \Illuminate\Support\Collection<int, Product>
     */
    public function extras(Reservation $r)
    {
        $taken = Charge::where('reservation_id', $r->id)->active()->whereNotNull('product_id')->pluck('product_id')->all();

        return Product::active()->where('online', true)->where('property_id', $r->property_id)
            ->whereNotIn('id', $taken)->orderBy('sort')->orderBy('name')->get();
    }

    /** Genera (o regenera) el enlace. Devuelve la URL con el token en claro: no se puede recuperar después. */
    public function issueLink(Reservation $r): string
    {
        if ($r->status !== Reservation::CONFIRMED || $r->departure->lt(today())) {
            throw new UnitNotAvailable(__('Solo se puede enviar el check-in online de reservas confirmadas y no pasadas.'));
        }

        $token = Str::random(48);
        $r->forceFill(['checkin_token_hash' => self::hash($token)])->save();

        return url("/checkin/{$token}");
    }

    public function sendLink(Reservation $r, string $url): void
    {
        if (! $r->holder_email) {
            throw new UnitNotAvailable(__('La reserva no tiene email: copia el enlace y envíalo por otro medio.'));
        }

        app(\App\Modules\Mail\PropertyMailer::class)->send($r->property_id, $r->holder_email, new CheckinLinkMail($r, $url, $this->context->require()->name));
        $r->forceFill(['checkin_link_sent_at' => now()])->save();
    }

    /** Reserva de un enlace válido, o null. Ya va filtrado por el cliente del subdominio. */
    public function find(string $token): ?Reservation
    {
        if (strlen($token) !== 48) {
            return null;
        }

        return Reservation::with('unit:id,name', 'property:id,name')
            ->where('checkin_token_hash', self::hash($token))
            ->where('status', Reservation::CONFIRMED)
            ->where('departure', '>=', today()->toDateString())
            ->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $guests
     * @param  array<int, string>  $extraIds  extras elegidos; los que no se ofrecen se ignoran
     */
    public function complete(Reservation $r, array $guests, string $eta, array $extraIds = []): Reservation
    {
        if ($r->online_checkin_at) {
            throw new UnitNotAvailable(__('El check-in online ya se completó. Si hay algún cambio, se revisa en recepción.'));
        }

        DB::transaction(function () use ($r, $guests, $eta, $extraIds) {
            $this->desk->storeGuests($r, $guests);
            foreach ($this->extras($r)->whereIn('id', $extraIds) as $product) {
                $this->folio->addProduct($r, $product, null, null);
            }
            $r->forceFill(['online_checkin_at' => now(), 'signed_at' => now(), 'eta' => $eta])->save();
        });

        $r->refresh();
        app(\App\Modules\Mail\MailAlerts::class)->onlineCheckin($r);

        return $r;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
