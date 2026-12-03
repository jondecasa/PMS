<?php

namespace App\Modules\Ses;

/**
 * Códigos de las tablas maestras de SES.Hospedajes y su correspondencia con
 * los valores de Kaku.
 *
 * La especificación v3.1.2 no publica las tablas: se consultan con la
 * operación "catalogo" del servicio. Estos valores siguen el ejemplo oficial
 * (NIF, H, EFECT, HJ) y deben comprobarse contra el catálogo real con
 * `php artisan ses:catalogo` en el entorno de pruebas antes de producción.
 */
final class Codes
{
    /** Tipo de documento de Kaku => TIPO_DOCUMENTO. */
    public const DOCUMENT = ['DNI' => 'NIF', 'NIE' => 'NIE', 'PASAPORTE' => 'PAS'];

    /** Sexo de Kaku (F mujer, M hombre, X otro) => SEXO (H hombre, M mujer, O otro). */
    public const SEX = ['F' => 'M', 'M' => 'H', 'X' => 'O'];

    /** Parentesco del menor con el adulto que lo acompaña (TIPO_PARENTESCO). */
    public const KINSHIP = [
        'HJ' => 'Hijo/a',
        'NI' => 'Nieto/a',
        'HR' => 'Hermano/a',
        'SB' => 'Sobrino/a',
        'BN' => 'Bisnieto/a',
        'TU' => 'Tutelado/a',
        'OT' => 'Otro',
    ];

    /** Tipo de pago (TIPO_PAGO). */
    public const PAYMENT_CASH = 'EFECT';
    public const PAYMENT_CARD = 'TARJT';
    public const PAYMENT_PLATFORM = 'PLATF';
    public const PAYMENT_AT_DESTINATION = 'DESTI';
    public const PAYMENT_TRANSFER = 'TRANS';
    public const PAYMENT_OTHER = 'OTRO';

    /** Forma de cobro de Kaku (Payment::METHODS) => tipo de pago. */
    public const PAYMENT_BY_METHOD = [
        'cash' => self::PAYMENT_CASH,
        'card' => self::PAYMENT_CARD,
        'online' => self::PAYMENT_CARD,
        'transfer' => self::PAYMENT_TRANSFER,
        'channel' => self::PAYMENT_PLATFORM,
        'other' => self::PAYMENT_OTHER,
    ];

    /** Documentos con los que el segundo apellido y el número de soporte son obligatorios. */
    public const SPANISH_DOCUMENTS = ['DNI', 'NIE'];
}
