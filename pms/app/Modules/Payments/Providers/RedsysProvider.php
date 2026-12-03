<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Redsys (TPV virtual de los bancos españoles).
 *
 * - Pago: "redirección": el navegador del huésped envía un formulario firmado
 *   a Redsys, que pide la tarjeta con 3DS y avisa al PMS con una notificación
 *   firmada (servidor a servidor) y en la vuelta (URLOK/URLKO).
 * - Confirmar preautorización, anularla y devolver: API REST firmada.
 *
 * Tipos de operación: 0 autorización, 1 preautorización, 2 confirmación de
 * preautorización, 3 devolución, 9 anulación de preautorización.
 */
class RedsysProvider implements GuestPaymentProvider
{
    public const ENDPOINTS = [
        'test' => ['redirect' => 'https://sis-t.redsys.es:25443/sis/realizarPago', 'rest' => 'https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST'],
        'live' => ['redirect' => 'https://sis.redsys.es/sis/realizarPago', 'rest' => 'https://sis.redsys.es/sis/rest/trataPeticionREST'],
    ];

    /** Credenciales públicas del entorno de pruebas de Redsys (documentación oficial). */
    public const TEST_CREDENTIALS = ['merchant_code' => '999008881', 'terminal' => '1', 'secret' => 'sq7HjrUOBfKmC576ILgskD5srU870gJ7'];

    public function start(GuestPayment $p, PaymentAccount $a, array $urls): array
    {
        $params = [
            'DS_MERCHANT_AMOUNT' => (string) self::cents($p->amount),
            'DS_MERCHANT_ORDER' => $p->order,
            'DS_MERCHANT_MERCHANTCODE' => $a->redsys_merchant_code,
            'DS_MERCHANT_CURRENCY' => '978',
            'DS_MERCHANT_TRANSACTIONTYPE' => $p->kind === 'preauth' ? '1' : '0',
            'DS_MERCHANT_TERMINAL' => $a->redsys_terminal,
            'DS_MERCHANT_MERCHANTURL' => $urls['notify'],
            'DS_MERCHANT_URLOK' => $urls['ok'],
            'DS_MERCHANT_URLKO' => $urls['ko'],
            'DS_MERCHANT_CONSUMERLANGUAGE' => '001',
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr($p->description, 0, 125),
            'DS_MERCHANT_MERCHANTNAME' => mb_substr($a->legalEntity->name, 0, 25),
        ];
        $b64 = RedsysSignature::encodeParams($params);

        return ['form' => [
            'action' => self::ENDPOINTS[$a->environment]['redirect'],
            'fields' => [
                'Ds_SignatureVersion' => RedsysSignature::VERSION,
                'Ds_MerchantParameters' => $b64,
                'Ds_Signature' => RedsysSignature::sign($b64, $p->order, $a->redsys_secret),
            ],
        ]];
    }

    /**
     * Resultado de una notificación o de la vuelta del navegador, si la firma
     * es buena. Ds_Response 0000-0099 = autorizada.
     */
    public function confirm(GuestPayment $p, PaymentAccount $a, array $input): array
    {
        $b64 = (string) ($input['Ds_MerchantParameters'] ?? '');
        $sig = (string) ($input['Ds_Signature'] ?? '');
        if ($b64 === '' || ! RedsysSignature::verify($b64, $sig, $a->redsys_secret)) {
            return ['status' => 'invalid'];
        }

        $d = RedsysSignature::decode($b64);
        if (($d['Ds_Order'] ?? null) !== $p->order || (int) ($d['Ds_Amount'] ?? -1) !== self::cents($p->amount)) {
            return ['status' => 'invalid']; // firma válida pero de otro pedido o importe
        }

        $code = (int) ($d['Ds_Response'] ?? 9999);
        $ok = $code >= 0 && $code <= 99;

        return [
            'status' => $ok ? ($p->kind === 'preauth' ? 'authorized' : 'paid') : 'failed',
            'provider_ref' => $d['Ds_AuthorisationCode'] ?? null,
            'failure' => $ok ? null : "Operación denegada por el banco (código {$code}).",
        ];
    }

    public function capture(GuestPayment $p, PaymentAccount $a, string $amount): void
    {
        $this->rest($a, $p->order, '2', $amount);
    }

    public function release(GuestPayment $p, PaymentAccount $a): void
    {
        $this->rest($a, $p->order, '9', (string) $p->amount);
    }

    public function refund(GuestPayment $p, PaymentAccount $a, string $amount): void
    {
        $this->rest($a, $p->order, '3', $amount);
    }

    private function rest(PaymentAccount $a, string $order, string $type, string $amount): void
    {
        $b64 = RedsysSignature::encodeParams([
            'DS_MERCHANT_AMOUNT' => (string) self::cents($amount),
            'DS_MERCHANT_ORDER' => $order,
            'DS_MERCHANT_MERCHANTCODE' => $a->redsys_merchant_code,
            'DS_MERCHANT_CURRENCY' => '978',
            'DS_MERCHANT_TRANSACTIONTYPE' => $type,
            'DS_MERCHANT_TERMINAL' => $a->redsys_terminal,
        ]);

        $res = Http::asJson()->acceptJson()->timeout(30)->post(self::ENDPOINTS[$a->environment]['rest'], [
            'Ds_SignatureVersion' => RedsysSignature::VERSION,
            'Ds_MerchantParameters' => $b64,
            'Ds_Signature' => RedsysSignature::sign($b64, $order, $a->redsys_secret),
        ]);

        $body = $res->json() ?? [];
        if (isset($body['errorCode'])) {
            throw new RuntimeException("Redsys rechazó la operación ({$body['errorCode']}).");
        }
        if (! RedsysSignature::verify((string) ($body['Ds_MerchantParameters'] ?? ''), (string) ($body['Ds_Signature'] ?? ''), $a->redsys_secret)) {
            throw new RuntimeException('Respuesta de Redsys sin firma válida.');
        }
        $code = (int) (RedsysSignature::decode($body['Ds_MerchantParameters'])['Ds_Response'] ?? 9999);
        // 0000-0099 autorizada; 0400 anulación aceptada; 0900 devolución/confirmación aceptada.
        if (! ($code <= 99 || in_array($code, [400, 900], true))) {
            throw new RuntimeException("Redsys denegó la operación (código {$code}).");
        }
    }

    public static function cents(string|float $amount): int
    {
        return (int) bcmul((string) $amount, '100', 0);
    }
}
