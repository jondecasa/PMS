<?php

namespace App\Http\Middleware;

use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Products\Models\Product;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comprueba, para cada reserva, unidad o cargo de la ruta, que su alojamiento
 * está entre los del usuario. Si no, 404. Se aplica a toda la zona autenticada,
 * así una ruta nueva queda protegida sin acordarse de ello.
 */
class EnsurePropertyAccess
{
    public function __construct(private PropertyAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        foreach ($request->route()?->parameters() ?? [] as $param) {
            $propertyId = match (true) {
                $param instanceof Reservation, $param instanceof Unit, $param instanceof Invoice, $param instanceof Product, $param instanceof ReservationGroup, $param instanceof PromoCode, $param instanceof CashShift => $param->property_id,
                $param instanceof Charge, $param instanceof GuestPayment, $param instanceof \App\Modules\Payments\Models\SavedCard => $param->reservation()->value('property_id'),
                default => false,
            };
            if ($propertyId !== false) {
                $this->access->assert($user, $propertyId);
            }
        }

        return $next($request);
    }
}
