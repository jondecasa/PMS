<?php

namespace App\Modules\Invoicing\TicketBai;

use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Firma XAdES-EPES envuelta (enveloped) de los ficheros TicketBAI.
 *
 * - ds:Signature es el último hijo del elemento raíz.
 * - Referencias: el documento entero (URI="", transformación enveloped) y las
 *   propiedades firmadas (xades:SignedProperties).
 * - RSA-SHA256, resúmenes SHA-256 y canonicalización C14N inclusiva.
 * - Propiedades firmadas: hora de firma, certificado firmante (huella y emisor)
 *   y la política de firma del territorio con su huella.
 */
final class Xades
{
    public const DS = 'http://www.w3.org/2000/09/xmldsig#';

    public const XADES = 'http://uri.etsi.org/01903/v1.3.2#';

    public const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    public const RSA_SHA256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';

    public const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';

    public const ENVELOPED = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';

    public const SIGNED_PROPERTIES = 'http://uri.etsi.org/01903#SignedProperties';

    /** Firma el documento (lo modifica) y devuelve el valor de la firma (base64). */
    public static function sign(DOMDocument $doc, Certificate $cert, string $territory, CarbonInterface $at): string
    {
        [$policyId, $policyDigest] = Territory::policy($territory);
        $root = $doc->documentElement;
        $id = bin2hex(random_bytes(8));

        // Resumen del documento antes de añadir la firma: es lo que queda tras la transformación enveloped.
        $docDigest = self::digest($doc->C14N());

        $sig = $doc->createElementNS(self::DS, 'ds:Signature');
        $sig->setAttribute('Id', "Signature-{$id}");
        $root->appendChild($sig);

        $signedInfo = self::ds($sig, 'SignedInfo');
        self::ds($signedInfo, 'CanonicalizationMethod')->setAttribute('Algorithm', self::C14N);
        self::ds($signedInfo, 'SignatureMethod')->setAttribute('Algorithm', self::RSA_SHA256);

        $ref = self::ds($signedInfo, 'Reference');
        $ref->setAttribute('Id', "Reference-{$id}");
        $ref->setAttribute('URI', '');
        self::ds(self::ds($ref, 'Transforms'), 'Transform')->setAttribute('Algorithm', self::ENVELOPED);
        self::ds($ref, 'DigestMethod')->setAttribute('Algorithm', self::SHA256);
        self::ds($ref, 'DigestValue', $docDigest);

        $propsRef = self::ds($signedInfo, 'Reference');
        $propsRef->setAttribute('Type', self::SIGNED_PROPERTIES);
        $propsRef->setAttribute('URI', "#SignedProperties-{$id}");
        self::ds($propsRef, 'DigestMethod')->setAttribute('Algorithm', self::SHA256);
        $propsDigest = self::ds($propsRef, 'DigestValue');

        $sigValue = self::ds($sig, 'SignatureValue');
        $sigValue->setAttribute('Id', "SignatureValue-{$id}");

        self::ds(self::ds(self::ds($sig, 'KeyInfo'), 'X509Data'), 'X509Certificate', $cert->base64Der());

        // Propiedades XAdES.
        $qp = $doc->createElementNS(self::XADES, 'xades:QualifyingProperties');
        $qp->setAttribute('Target', "#Signature-{$id}");
        self::ds($sig, 'Object')->appendChild($qp);
        $sp = self::xa($qp, 'SignedProperties');
        $sp->setAttribute('Id', "SignedProperties-{$id}");
        $ssp = self::xa($sp, 'SignedSignatureProperties');
        self::xa($ssp, 'SigningTime', $at->copy()->setTimezone(config('ticketbai.timezone'))->format('Y-m-d\TH:i:sP'));

        $certEl = self::xa(self::xa($ssp, 'SigningCertificate'), 'Cert');
        $certDigest = self::xa($certEl, 'CertDigest');
        self::ds($certDigest, 'DigestMethod')->setAttribute('Algorithm', self::SHA256);
        self::ds($certDigest, 'DigestValue', $cert->digest());
        $issuerSerial = self::xa($certEl, 'IssuerSerial');
        self::ds($issuerSerial, 'X509IssuerName', $cert->issuerName());
        self::ds($issuerSerial, 'X509SerialNumber', $cert->serialNumber());

        $policy = self::xa(self::xa($ssp, 'SignaturePolicyIdentifier'), 'SignaturePolicyId');
        self::xa(self::xa($policy, 'SigPolicyId'), 'Identifier', $policyId);
        $policyHash = self::xa($policy, 'SigPolicyHash');
        self::ds($policyHash, 'DigestMethod')->setAttribute('Algorithm', self::SHA256);
        self::ds($policyHash, 'DigestValue', $policyDigest);
        self::xa(self::xa(self::xa($policy, 'SigPolicyQualifiers'), 'SigPolicyQualifier'), 'SPURI', $policyId);

        $format = self::xa(self::xa($sp, 'SignedDataObjectProperties'), 'DataObjectFormat');
        $format->setAttribute('ObjectReference', "#Reference-{$id}");
        self::xa($format, 'MimeType', 'text/xml');

        // Resumen de las propiedades ya colocadas en el documento (con sus espacios de nombres).
        $propsDigest->appendChild($doc->createTextNode(self::digest($sp->C14N())));

        if (! openssl_sign($signedInfo->C14N(), $raw, $cert->key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('No se ha podido firmar el fichero TicketBAI.');
        }
        $value = base64_encode($raw);
        $sigValue->appendChild($doc->createTextNode($value));

        return $value;
    }

    /**
     * Comprueba la firma de un fichero: resúmenes de las dos referencias y la
     * firma de SignedInfo con el certificado incluido.
     *
     * @return array<int, string> errores (vacío = firma válida)
     */
    public static function verify(string $xml): array
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml)) {
            return ['El fichero no es XML válido.'];
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('ds', self::DS);
        $sig = $xp->query('/*/ds:Signature')->item(0);
        if (! $sig instanceof DOMElement) {
            return ['El fichero no está firmado.'];
        }
        $errors = [];
        $signedInfo = $xp->query('ds:SignedInfo', $sig)->item(0);
        foreach ($xp->query('ds:Reference', $signedInfo) as $ref) {
            /** @var DOMElement $ref */
            $uri = $ref->getAttribute('URI');
            $expected = $xp->query('ds:DigestValue', $ref)->item(0)?->textContent;
            if ($uri === '') {
                $copy = new DOMDocument;
                $copy->loadXML($xml);
                $s = (new DOMXPath($copy))->query('/*/*[local-name()="Signature"]')->item(0);
                $s->parentNode->removeChild($s);
                $actual = self::digest($copy->C14N());
            } else {
                $target = $xp->query('//*[@Id="'.substr($uri, 1).'"]')->item(0);
                $actual = $target ? self::digest($target->C14N()) : null;
            }
            if ($actual !== $expected) {
                $errors[] = "El resumen de la referencia «{$uri}» no coincide.";
            }
        }
        $certB64 = $xp->query('ds:KeyInfo/ds:X509Data/ds:X509Certificate', $sig)->item(0)?->textContent;
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split((string) $certB64, 64, "\n")."-----END CERTIFICATE-----\n";
        $value = base64_decode((string) $xp->query('ds:SignatureValue', $sig)->item(0)?->textContent);
        if (openssl_verify($signedInfo->C14N(), $value, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            $errors[] = 'La firma no corresponde al certificado.';
        }

        return $errors;
    }

    private static function digest(string $data): string
    {
        return base64_encode(hash('sha256', $data, true));
    }

    private static function ds(DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        return self::add($parent, self::DS, "ds:{$name}", $text);
    }

    private static function xa(DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        return self::add($parent, self::XADES, "xades:{$name}", $text);
    }

    private static function add(DOMElement $parent, string $ns, string $qname, ?string $text): DOMElement
    {
        $el = $parent->ownerDocument->createElementNS($ns, $qname);
        if ($text !== null) {
            $el->appendChild($parent->ownerDocument->createTextNode($text));
        }
        $parent->appendChild($el);

        return $el;
    }
}
