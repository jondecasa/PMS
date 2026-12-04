<?php

namespace App\Modules\Ses;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;

/**
 * Parte de viajeros (PV) de una reserva para SES.Hospedajes: comprueba que
 * estén todos los datos obligatorios y genera el XML de la solicitud
 * (especificación v3.1.2, apartado 3.1.1.1 y bloques 4.1 y 4.2).
 */
class TravellerReport
{
    public const NAMESPACE = 'http://www.neg.hospedajes.mir.es/altaParteHospedaje';

    /** Canales que cobran al huésped por su cuenta (pago a través de plataforma). */
    private const PLATFORM_CHANNELS = ['booking', 'airbnb', 'expedia'];

    /** Canales que, si Channex no dice quién cobra, cobran ellos (Booking.com suele cobrarse en el alojamiento). */
    private const CHANNELS_THAT_COLLECT = ['airbnb', 'expedia'];

    /**
     * Datos que faltan o no son válidos para enviar el parte. Vacío = se puede enviar.
     *
     * @return array<int, string>
     */
    public function problems(Reservation $r, bool $requireCodes): array
    {
        $r->loadMissing('guests', 'property.legalEntity');
        $out = [];

        if ($requireCodes) {
            if (! $r->property->ses_establishment_code) {
                $out[] = __('El alojamiento no tiene código de establecimiento de SES.Hospedajes.');
            }
            $entity = $r->property->legalEntity;
            if (! $entity?->ses_landlord_code || ! $entity->ses_ws_user || ! $entity->ses_ws_password) {
                $out[] = __('La sociedad no tiene las credenciales del servicio web de SES.Hospedajes.');
            }
        }

        $guests = $r->guests->sortByDesc('is_holder')->values();
        if ($guests->isEmpty()) {
            return [...$out, __('No hay huéspedes registrados.')];
        }

        $entry = CarbonImmutable::parse($r->arrival->toDateString());
        $hasContact = $guests->contains(fn (Guest $g) => $g->phone || $g->email) || $r->holder_phone || $r->holder_email;
        if (! $hasContact) {
            $out[] = __('Falta un teléfono o email de contacto.');
        }

        foreach ($guests as $g) {
            $who = trim("{$g->first_name} {$g->last_name}");
            $missing = [];
            $adult = $this->isAdult($g, $entry);
            // Segundo apellido y soporte solo cuando se envía un DNI o NIE (un menor puede no tener documento).
            $spanishDoc = $g->document_number && in_array($g->document_type, Codes::SPANISH_DOCUMENTS, true);

            if (! $g->birth_date) {
                $missing[] = __('fecha de nacimiento');
            }
            if ($adult && (! $g->document_type || ! $g->document_number)) {
                $missing[] = __('documento');
            }
            if ($spanishDoc && ! $this->surnames($g)[1]) {
                $missing[] = __('segundo apellido');
            }
            if ($spanishDoc && ! $g->document_support) {
                $missing[] = __('número de soporte del documento');
            }
            if (! $g->address || ! $g->postal_code || ! Countries::alpha3($g->country)) {
                $missing[] = __('domicilio');
            } elseif (strtoupper($g->country) === 'ES' ? ! preg_match('/^\d{5}$/', (string) $g->municipality_code) : ! $g->municipality_name) {
                $missing[] = __('municipio del domicilio');
            }
            if (! $adult && ! $g->kinship) {
                $missing[] = __('parentesco (es menor de edad)');
            }
            if ($g->nationality && ! Countries::alpha3($g->nationality)) {
                $missing[] = __('nacionalidad válida');
            }
            if ($missing) {
                $out[] = __(':who: falta :fields.', ['who' => $who, 'fields' => implode(', ', $missing)]);
            }
        }

        return $out;
    }

    /** XML de la solicitud de alta de partes de viajeros para una o varias reservas del mismo alojamiento. */
    public function xml(Reservation ...$reservations): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NAMESPACE, 'alt:peticion');
        $doc->appendChild($root);
        $solicitud = $this->add($root, 'solicitud');
        $this->add($solicitud, 'codigoEstablecimiento', $reservations[0]->property->ses_establishment_code ?: '0000000000');

        foreach ($reservations as $r) {
            $r->loadMissing('guests', 'property');
            $com = $this->add($solicitud, 'comunicacion');

            $contrato = $this->add($com, 'contrato');
            $this->add($contrato, 'referencia', mb_substr($r->code, 0, 50));
            $this->add($contrato, 'fechaContrato', $r->created_at->toDateString());
            $this->add($contrato, 'fechaEntrada', ($r->checked_in_at ?? $r->arrival)->format('Y-m-d\TH:i:s'));
            $this->add($contrato, 'fechaSalida', $r->departure->format('Y-m-d').'T00:00:00');
            $this->add($contrato, 'numPersonas', (string) max($r->guests->count(), (int) $r->adults + (int) $r->children));
            $this->add($contrato, 'numHabitaciones', '1');
            $pago = $this->add($contrato, 'pago');
            $this->add($pago, 'tipoPago', $this->paymentType($r));

            $guests = $r->guests->sortByDesc('is_holder')->values();
            // Los acompañantes sin contacto propio usan el del titular o el de la reserva.
            $fallbackPhone = $guests->first(fn ($g) => $g->phone)?->phone ?? $r->holder_phone;
            $fallbackEmail = $guests->first(fn ($g) => $g->email)?->email ?? $r->holder_email;
            $entry = CarbonImmutable::parse($r->arrival->toDateString());

            foreach ($guests as $g) {
                $p = $this->add($com, 'persona');
                [$surname1, $surname2] = $this->surnames($g);
                $this->add($p, 'rol', 'VI');
                $this->add($p, 'nombre', mb_substr($g->first_name, 0, 50));
                $this->add($p, 'apellido1', mb_substr($surname1, 0, 50));
                $this->add($p, 'apellido2', $surname2 ? mb_substr($surname2, 0, 50) : null);
                if ($g->document_number && ($this->isAdult($g, $entry) || $g->document_type)) {
                    $this->add($p, 'tipoDocumento', Codes::DOCUMENT[$g->document_type] ?? null);
                    $this->add($p, 'numeroDocumento', strtoupper(str_replace([' ', '-'], '', $g->document_number)));
                    if (in_array($g->document_type, Codes::SPANISH_DOCUMENTS, true)) {
                        $this->add($p, 'soporteDocumento', strtoupper((string) $g->document_support));
                    }
                }
                $this->add($p, 'fechaNacimiento', $g->birth_date);
                $this->add($p, 'nacionalidad', Countries::alpha3($g->nationality));
                $this->add($p, 'sexo', Codes::SEX[$g->sex] ?? null);

                $dir = $this->add($p, 'direccion');
                $this->add($dir, 'direccion', mb_substr((string) $g->address, 0, 100));
                if (strtoupper((string) $g->country) === 'ES') {
                    $this->add($dir, 'codigoMunicipio', $g->municipality_code);
                } else {
                    $this->add($dir, 'nombreMunicipio', mb_substr((string) $g->municipality_name, 0, 100));
                }
                $this->add($dir, 'codigoPostal', $g->postal_code);
                $this->add($dir, 'pais', Countries::alpha3($g->country));

                $phone = $g->phone ?: ($g->email ? null : $fallbackPhone);
                $email = $g->email ?: ($g->phone ? null : $fallbackEmail);
                $this->add($p, 'telefono', $phone ? mb_substr($phone, 0, 20) : null);
                $this->add($p, 'correo', $email ? mb_substr($email, 0, 250) : null);
                if (! $this->isAdult($g, $entry)) {
                    $this->add($p, 'parentesco', $g->kinship);
                }
            }
        }

        return $doc->saveXML();
    }

    /**
     * Tipo de pago:
     *  - Si el canal cobra la reserva (Channex lo dice; Airbnb y Expedia, si
     *    no se sabe), pago a través de plataforma.
     *  - Si no, la forma de cobro que más importe suma en la caja de la
     *    reserva (una de Booking.com que se cobra en el alojamiento, también).
     *  - Tarjeta si solo hay un pago o preautorización online; sin cobros, en destino.
     */
    public function paymentType(Reservation $r): string
    {
        $otaCollects = $r->ota_collects ?? in_array($r->channel, self::CHANNELS_THAT_COLLECT, true);
        if (in_array($r->channel, self::PLATFORM_CHANNELS, true) && $otaCollects) {
            return Codes::PAYMENT_PLATFORM;
        }
        $method = Payment::where('reservation_id', $r->id)->get(['method', 'amount'])
            ->groupBy('method')
            ->map(fn ($ps) => $ps->reduce(fn ($sum, $p) => bcadd($sum, (string) $p->amount, 2), '0'))
            ->filter(fn ($sum) => bccomp($sum, '0', 2) > 0)
            ->sort(fn ($a, $b) => bccomp($b, $a, 2))
            ->keys()->first();
        if ($method) {
            return Codes::PAYMENT_BY_METHOD[$method] ?? Codes::PAYMENT_OTHER;
        }
        if (GuestPayment::where('reservation_id', $r->id)->whereIn('status', ['paid', 'authorized'])->exists()) {
            return Codes::PAYMENT_CARD;
        }

        return Codes::PAYMENT_AT_DESTINATION;
    }

    /**
     * Primer y segundo apellido. Los huéspedes registrados antes de separar los
     * apellidos los tienen juntos: se separan por el primer espacio.
     *
     * @return array{0: string, 1: ?string}
     */
    public function surnames(Guest $g): array
    {
        if ($g->second_last_name) {
            return [trim((string) $g->last_name), trim($g->second_last_name)];
        }
        $parts = preg_split('/\s+/', trim((string) $g->last_name), 2);

        return [$parts[0] ?? '', $parts[1] ?? null];
    }

    public function isAdult(Guest $g, CarbonImmutable $on): bool
    {
        return ! $g->birth_date || CarbonImmutable::parse($g->birth_date)->addYears(18)->lte($on);
    }

    private function add(DOMElement $parent, string $name, ?string $value = ''): ?DOMElement
    {
        if ($value === null) {
            return null;
        }
        $el = $parent->ownerDocument->createElement($name);
        if ($value !== '') {
            $el->appendChild($parent->ownerDocument->createTextNode($value));
        }
        $parent->appendChild($el);

        return $el;
    }
}
