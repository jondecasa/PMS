<?php

namespace App\Modules\Ses;

use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Reservation;
use DOMDocument;
use DOMElement;

/**
 * Comunicación de una reserva de hospedaje (RH) a SES.Hospedajes
 * (especificación v3.1.2, apartado 3.1.1.2): el titular de la reserva (rol TI)
 * y, si ya se conocen, los viajeros (rol VI). A diferencia del parte de
 * viajeros, el documento y el domicilio son opcionales; basta con el nombre,
 * el primer apellido y un teléfono o un email.
 */
class BookingReport
{
    public const NAMESPACE = 'http://www.neg.hospedajes.mir.es/altaReservaHospedaje';

    public const CANCEL_NAMESPACE = 'http://www.neg.hospedajes.mir.es/anularComunicacion';

    public function __construct(private TravellerReport $parte) {}

    /**
     * Datos que faltan para comunicar la reserva. Vacío = se puede enviar.
     *
     * @return array<int, string>
     */
    public function problems(Reservation $r, bool $requireCodes): array
    {
        $r->loadMissing('property.legalEntity');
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
        [$name, $surname] = $this->holderName($r);
        if (! $name || ! $surname) {
            $out[] = __('Falta el nombre y el apellido del titular de la reserva.');
        }
        if (! $r->holder_phone && ! $r->holder_email) {
            $out[] = __('Falta un teléfono o email del titular de la reserva.');
        }

        return $out;
    }

    /**
     * Huella de los datos que se comunican: si cambia, la comunicación
     * anterior ya no vale y hay que anularla y enviar otra.
     */
    public function fingerprint(Reservation $r): string
    {
        return hash('sha256', implode('|', [
            $r->property_id, $r->code, $r->arrival->toDateString(), $r->departure->toDateString(),
            (int) $r->adults + (int) $r->children, $r->holder_name, $r->holder_phone, $r->holder_email,
        ]));
    }

    /** XML del alta de reservas de hospedaje. */
    public function xml(Reservation ...$reservations): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NAMESPACE, 'alt:peticion');
        $doc->appendChild($root);
        $solicitud = $this->add($root, 'solicitud');

        foreach ($reservations as $r) {
            $r->loadMissing('guests', 'property');
            $com = $this->add($solicitud, 'comunicacion');

            $est = $this->add($com, 'establecimiento');
            $this->add($est, 'codigo', $r->property->ses_establishment_code ?: '0000000000');

            $contrato = $this->add($com, 'contrato');
            $this->add($contrato, 'referencia', mb_substr($r->code, 0, 50));
            $this->add($contrato, 'fechaContrato', $r->created_at->toDateString());
            // La hora de llegada no se sabe al reservar: la especificación pide T00:00:00.
            $this->add($contrato, 'fechaEntrada', $r->arrival->format('Y-m-d').'T00:00:00');
            $this->add($contrato, 'fechaSalida', $r->departure->format('Y-m-d').'T00:00:00');
            $this->add($contrato, 'numPersonas', (string) max(1, (int) $r->adults + (int) $r->children));
            $this->add($contrato, 'numHabitaciones', '1');
            $pago = $this->add($contrato, 'pago');
            $this->add($pago, 'tipoPago', $this->parte->paymentType($r));

            [$name, $surname1, $surname2] = $this->holderName($r);
            $titular = $this->add($com, 'persona');
            $this->add($titular, 'rol', 'TI');
            $this->add($titular, 'nombre', mb_substr($name, 0, 50));
            $this->add($titular, 'apellido1', mb_substr($surname1, 0, 50));
            $this->add($titular, 'apellido2', $surname2 ? mb_substr($surname2, 0, 50) : null);
            $this->add($titular, 'telefono', $r->holder_phone ? mb_substr($r->holder_phone, 0, 20) : null);
            $this->add($titular, 'correo', $r->holder_email ? mb_substr($r->holder_email, 0, 250) : null);

            // Viajeros ya registrados (p. ej. por el check-in online), con lo que se sepa de ellos.
            foreach ($r->guests->sortByDesc('is_holder')->values() as $g) {
                $this->traveller($com, $g, $r);
            }
        }

        return $doc->saveXML();
    }

    /**
     * XML de la anulación de comunicaciones (operación B).
     *
     * @param  array<int, string>  $codes  códigos de comunicación
     */
    public static function cancelXml(array $codes): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElementNS(self::CANCEL_NAMESPACE, 'anul:comunicaciones');
        foreach ($codes as $code) {
            $root->appendChild($doc->createElementNS(self::CANCEL_NAMESPACE, 'anul:codigoComunicacion', $code));
        }
        $doc->appendChild($root);

        return $doc->saveXML();
    }

    /**
     * Nombre y apellidos del titular: del huésped titular si ya está
     * registrado; si no, del nombre de la reserva (la primera palabra es el
     * nombre y el resto, los apellidos).
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    public function holderName(Reservation $r): array
    {
        $g = $r->relationLoaded('guests') ? $r->guests->firstWhere('is_holder', true) : $r->guests()->where('is_holder', true)->first();
        if ($g && $g->first_name && $g->last_name) {
            [$s1, $s2] = $this->parte->surnames($g);

            return [trim($g->first_name), $s1, $s2];
        }
        $parts = preg_split('/\s+/', trim((string) $r->holder_name)) ?: [];
        $name = array_shift($parts) ?? '';

        return [$name, $parts[0] ?? '', isset($parts[1]) ? implode(' ', array_slice($parts, 1)) : null];
    }

    private function traveller(DOMElement $com, Guest $g, Reservation $r): void
    {
        if (! $g->first_name || ! $g->last_name) {
            return;
        }
        [$s1, $s2] = $this->parte->surnames($g);
        $p = $this->add($com, 'persona');
        $this->add($p, 'rol', 'VI');
        $this->add($p, 'nombre', mb_substr($g->first_name, 0, 50));
        $this->add($p, 'apellido1', mb_substr($s1, 0, 50));
        $this->add($p, 'apellido2', $s2 ? mb_substr($s2, 0, 50) : null);
        if ($g->document_type && $g->document_number && isset(Codes::DOCUMENT[$g->document_type])) {
            $this->add($p, 'tipoDocumento', Codes::DOCUMENT[$g->document_type]);
            $this->add($p, 'numeroDocumento', strtoupper(str_replace([' ', '-'], '', $g->document_number)));
        }
        $this->add($p, 'fechaNacimiento', $g->birth_date ?: null);
        $this->add($p, 'nacionalidad', Countries::alpha3($g->nationality));
        $this->add($p, 'sexo', Codes::SEX[$g->sex] ?? null);
        if ($g->address && $g->postal_code && Countries::alpha3($g->country)) {
            $spain = strtoupper((string) $g->country) === 'ES';
            if ($spain ? Municipalities::exists($g->municipality_code) : (bool) $g->municipality_name) {
                $dir = $this->add($p, 'direccion');
                $this->add($dir, 'direccion', mb_substr((string) $g->address, 0, 100));
                $spain
                    ? $this->add($dir, 'codigoMunicipio', $g->municipality_code)
                    : $this->add($dir, 'nombreMunicipio', mb_substr((string) $g->municipality_name, 0, 100));
                $this->add($dir, 'codigoPostal', $g->postal_code);
                $this->add($dir, 'pais', Countries::alpha3($g->country));
            }
        }
        // Uno de los tres contactos es obligatorio en cada persona: si no tiene, el del titular.
        $phone = $g->phone ?: ($g->email ? null : $r->holder_phone);
        $email = $g->email ?: ($g->phone || $phone ? null : $r->holder_email);
        $this->add($p, 'telefono', $phone ? mb_substr($phone, 0, 20) : null);
        $this->add($p, 'correo', $email ? mb_substr($email, 0, 250) : null);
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
