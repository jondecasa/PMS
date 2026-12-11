<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Jobs\SendTravellerReport;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\Codes;
use App\Modules\Ses\Countries;
use App\Modules\Reservations\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Operaciones de recepción sobre una reserva: entrada, salida, cobro y cancelación. */
class FrontDesk
{
    /**
     * Check-in: registra a los huéspedes (documentos cifrados), la firma y el
     * cobro, y encola el parte de viajeros para SES.Hospedajes.
     *
     * @param  array<int, array<string, mixed>>  $guests
     */
    public function checkIn(Reservation $r, array $guests, ?string $amount, string $method = 'cash'): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable(__('Solo se puede hacer el check-in de una reserva confirmada.'));
        }
        if ($r->arrival->isFuture()) {
            throw new UnitNotAvailable(__('La llegada es el :date.', ['date' => $r->arrival->format('d/m')]));
        }

        DB::transaction(function () use ($r, $guests, $amount, $method) {
            // Si había datos del check-in online, se sustituyen por los revisados en recepción.
            $this->storeGuests($r, $guests);

            $r->forceFill([
                'status' => Reservation::CHECKED_IN,
                'checked_in_at' => now(),
                'signed_at' => now(),
                'ses_status' => 'queued',
            ])->save();
            $this->pay($r, number_format((float) ($amount ?? 0), 2, '.', ''), $method);
        });

        // Tasa turística: con los huéspedes ya registrados (su edad decide quién está exento).
        app(\App\Modules\TouristTax\TouristTax::class)->sync($r, auth()->id());

        // Dentro del cliente activo: el trabajo lleva el cliente consigo.
        SendTravellerReport::dispatch($r->id);

        return $r->refresh();
    }

    /**
     * Sustituye los huéspedes registrados de una reserva. Documento y fecha de
     * nacimiento quedan cifrados con la clave del cliente (cast TenantEncrypted).
     *
     * @param  array<int, array<string, mixed>>  $guests
     */
    public function storeGuests(Reservation $r, array $guests): void
    {
        $r->guests()->delete();
        foreach (array_values($guests) as $i => $g) {
            $r->guests()->create([
                'is_holder' => $i === 0,
                'first_name' => $g['first_name'],
                'last_name' => $g['last_name'],
                'document_type' => $g['document_type'],
                'document_number' => $g['document_number'] ?? null,
                'birth_date' => $g['birth_date'],
                'document_issued_at' => $g['document_issued_at'] ?? null,
                'nationality' => strtoupper($g['nationality']),
                'sex' => $g['sex'] ?? null,
                'second_last_name' => $g['second_last_name'] ?? null,
                'document_support' => isset($g['document_support']) ? strtoupper($g['document_support']) : null,
                'address' => $g['address'] ?? null,
                'postal_code' => $g['postal_code'] ?? null,
                'country' => isset($g['country']) ? strtoupper($g['country']) : null,
                'municipality_code' => strtoupper($g['country'] ?? '') === 'ES' ? ($g['municipality_code'] ?? null) : null,
                'municipality_name' => $g['municipality_name'] ?? null,
                'phone' => $g['phone'] ?? null,
                'email' => $g['email'] ?? null,
                'kinship' => $g['kinship'] ?? null,
            ]);
        }

        // El documento del titular queda en la ficha del cliente.
        $holder = array_values($guests)[0] ?? null;
        if ($r->customer_id && $holder && filled($holder['document_number'] ?? null)) {
            Customer::whereKey($r->customer_id)->first()?->forceFill([
                'document_type' => $holder['document_type'], 'document_number' => strtoupper(trim($holder['document_number'])),
            ])->save();
        }
    }

    /** Reglas de validación de los huéspedes, compartidas por recepción y check-in online. */
    public static function guestRules(): array
    {
        return [
            'guests' => ['required', 'array', 'min:1', 'max:20'],
            'guests.*.first_name' => ['required', 'string', 'max:80'],
            'guests.*.last_name' => ['required', 'string', 'max:120'],
            'guests.*.document_type' => ['required', 'in:DNI,NIE,PASAPORTE'],
            'guests.*.document_number' => ['nullable', 'string', 'max:20'], // obligatorio para adultos: guestErrors()
            'guests.*.nationality' => ['required', 'string', 'size:2'],
            'guests.*.birth_date' => ['required', 'date_format:Y-m-d', 'before:today'],
            'guests.*.document_issued_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'guests.*.sex' => ['nullable', 'in:M,F,X'],
            // Datos del parte de viajeros de SES.Hospedajes (RD 933/2021).
            'guests.*.second_last_name' => ['nullable', 'required_if:guests.*.document_type,DNI,NIE', 'string', 'max:50'],
            'guests.*.document_support' => ['nullable', 'string', 'max:9'], // obligatorio con DNI/NIE: guestErrors()
            'guests.*.address' => ['required', 'string', 'max:100'],
            'guests.*.postal_code' => ['required', 'string', 'max:20'],
            'guests.*.country' => ['required', 'string', 'size:2', Rule::in(array_keys(Countries::ALPHA3))],
            'guests.*.municipality_code' => ['nullable', 'required_if:guests.*.country,ES', 'digits:5'],
            'guests.*.municipality_name' => ['nullable', 'required_unless:guests.*.country,ES', 'string', 'max:100'],
            'guests.*.phone' => ['nullable', 'string', 'max:20'],
            'guests.*.email' => ['nullable', 'email', 'max:250'],
            'guests.0.phone' => ['nullable', 'required_without:guests.0.email', 'string', 'max:20'],
            'guests.*.kinship' => ['nullable', Rule::in(array_keys(Codes::KINSHIP))],
        ];
    }

    /**
     * Comprobaciones entre campos de los huéspedes: los menores necesitan su
     * parentesco con un adulto del grupo (RD 933/2021).
     *
     * @param  array<int, array<string, mixed>>  $guests
     * @return array<string, string>  campo => error
     */
    public static function guestErrors(array $guests, string $arrival): array
    {
        $errors = [];
        $adultOn = \Carbon\CarbonImmutable::parse($arrival)->subYears(18)->toDateString();
        foreach (array_values($guests) as $i => $g) {
            $minor = ($g['birth_date'] ?? '') > $adultOn;
            if (! $minor && empty($g['document_number'])) {
                $errors["guests.{$i}.document_number"] = __('Falta el número de documento.');
            }
            if (! empty($g['document_number']) && in_array($g['document_type'] ?? '', Codes::SPANISH_DOCUMENTS, true) && empty($g['document_support'])) {
                $errors["guests.{$i}.document_support"] = __('Falta el número de soporte del documento.');
            }
            if (strtoupper($g['country'] ?? '') === 'ES' && ! empty($g['municipality_code']) && ! \App\Modules\Ses\Municipalities::exists($g['municipality_code'])) {
                $errors["guests.{$i}.municipality_code"] = __('Ese código no es de ningún municipio del INE.');
            }
            if ($minor && empty($g['kinship'])) {
                $errors["guests.{$i}.kinship"] = __('Es menor de edad: indica su parentesco con un adulto del grupo.');
            }
        }

        return $errors;
    }

    public function checkOut(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CHECKED_IN) {
            throw new UnitNotAvailable(__('La reserva no está en casa.'));
        }
        app(\App\Modules\TouristTax\TouristTax::class)->sync($r, auth()->id());
        $r->refresh();
        if (bccomp($this->balance($r), '0', 2) > 0) {
            throw new UnitNotAvailable(__('Quedan :amount pendientes: cóbralos antes de la salida.', ['amount' => \App\Support\Money::format($this->balance($r))]));
        }

        DB::transaction(function () use ($r) {
            $r->forceFill(['status' => Reservation::CHECKED_OUT, 'checked_out_at' => now()])->save();
            app(\App\Modules\Housekeeping\Housekeeping::class)->set($r->unit, 'dirty', auth()->user(), 'checkout');
        });

        return $r->refresh();
    }

    /**
     * Apunta un cobro (o, en negativo, una devolución): suma a lo pagado y queda
     * en la caja con su forma de pago y quién lo hizo.
     */
    public function pay(Reservation $r, string $amount, string $method = 'cash', ?string $guestPaymentId = null, ?string $note = null): Reservation
    {
        if (bccomp($amount, '0', 2) === 0) {
            return $r;
        }
        // El turno de caja abierto de quien cobra (los cobros online o de canal no van a ninguna caja).
        $shift = $guestPaymentId || ! in_array($method, Payment::MANUAL, true) ? null
            : app(\App\Modules\Cash\CashDrawer::class)->shiftForPayment($r->property_id, auth()->id(), $method);
        DB::transaction(function () use ($r, $amount, $method, $guestPaymentId, $note, $shift) {
            $r->forceFill(['paid' => bcadd((string) $r->paid, $amount, 2)])->save();
            Payment::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'amount' => $amount, 'method' => $method,
                'guest_payment_id' => $guestPaymentId, 'user_id' => auth()->id(), 'note' => $note, 'paid_at' => now(),
                'cash_shift_id' => $shift,
            ]);
        });

        return $r;
    }

    public function cancel(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable(__('Solo se pueden cancelar reservas confirmadas.'));
        }
        $r->forceFill(['status' => Reservation::CANCELLED])->save();
        app(\App\Modules\TouristTax\TouristTax::class)->sync($r, auth()->id());

        return $r;
    }

    /** Pendiente de cobro: alojamiento + extras no anulados − pagado. */
    public function balance(Reservation $r): string
    {
        return bcsub(bcadd((string) $r->total, (string) ($r->extras ?? '0'), 2), (string) $r->paid, 2);
    }
}
