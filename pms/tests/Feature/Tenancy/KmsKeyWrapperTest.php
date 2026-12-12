<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Customers\Models\Customer;
use App\Tenancy\Encryption\KeyWrapper;
use App\Tenancy\Encryption\Kms\AwsKms;
use App\Tenancy\Encryption\KmsKeyWrapper;
use App\Tenancy\Encryption\LocalKeyWrapper;
use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;
use DateTimeImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Claves de cliente envueltas por un KMS (AWS KMS, Vault Transit), rotación y paso de la clave local al KMS. */
class KmsKeyWrapperTest extends TestCase
{
    private function reload(array $config): void
    {
        config($config);
        app()->forgetInstance(KeyWrapper::class);
        app()->forgetInstance(TenantKeyring::class);
    }

    /** Vault Transit simulado: «cifra» con un prefijo y comprueba el token. */
    private function fakeVault(): void
    {
        Http::fake(['vault.test:8200/*' => function (Request $r) {
            if ($r->header('X-Vault-Token')[0] !== 's.token') {
                return Http::response(['errors' => ['permission denied']], 403);
            }

            return str_contains($r->url(), '/encrypt/')
                ? Http::response(['data' => ['ciphertext' => 'vault:v1:'.base64_encode('SECRETO|'.$r['plaintext'])]])
                : Http::response(['data' => ['plaintext' => substr(base64_decode(substr($r['ciphertext'], 9)), 8)]]);
        }]);
    }

    private function vaultConfig(): array
    {
        return ['tenancy.key_wrapper' => 'vault', 'tenancy.kms.vault.address' => 'https://vault.test:8200', 'tenancy.kms.vault.token' => 's.token', 'tenancy.kms.vault.key' => 'kaku-tenants'];
    }

    public function test_firma_sigv4_con_el_ejemplo_de_la_documentacion_de_aws(): void
    {
        // Ejemplo oficial de Signature Version 4 (IAM ListUsers, 30/08/2015).
        $headers = AwsKms::sign('GET', 'https://iam.amazonaws.com/?Action=ListUsers&Version=2010-05-08',
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'], '', 'us-east-1', 'iam',
            'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', null, new DateTimeImmutable('2015-08-30T12:36:00Z'));

        $this->assertSame('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/iam/aws4_request, SignedHeaders=content-type;host;x-amz-date, '
            .'Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7', $headers['Authorization']);
        $this->assertSame('20150830T123600Z', $headers['X-Amz-Date']);
    }

    public function test_aws_kms_envuelve_con_el_contexto_del_cliente(): void
    {
        $sent = [];
        Http::fake(['kms.eu-west-1.amazonaws.com/*' => function (Request $r) use (&$sent) {
            $sent[] = $r;
            $body = json_decode($r->body(), true);

            return $r->header('X-Amz-Target')[0] === 'TrentService.Encrypt'
                ? Http::response(['CiphertextBlob' => base64_encode(json_encode([$body['EncryptionContext'], $body['Plaintext']])), 'KeyId' => $body['KeyId']])
                : (json_decode(base64_decode($body['CiphertextBlob']), true)[0] === $body['EncryptionContext']
                    ? Http::response(['Plaintext' => json_decode(base64_decode($body['CiphertextBlob']), true)[1]])
                    : Http::response(['__type' => 'InvalidCiphertextException', 'message' => 'contexto distinto'], 400));
        }]);
        $wrapper = new KmsKeyWrapper(new AwsKms('eu-west-1', 'alias/kaku', 'AKIA', 'secreto', 'token-sesion'));

        $wrapped = $wrapper->wrap('clave-de-datos-32-bytes-aaaaaaaa', 'tenant-1');
        $this->assertStringStartsWith('kms:aws:', $wrapped);
        $this->assertSame('clave-de-datos-32-bytes-aaaaaaaa', $wrapper->unwrap($wrapped, 'tenant-1'));

        $r = $sent[0];
        $this->assertSame('application/x-amz-json-1.1', $r->header('Content-Type')[0]);
        $this->assertSame('token-sesion', $r->header('X-Amz-Security-Token')[0]);
        $this->assertMatchesRegularExpression('#^AWS4-HMAC-SHA256 Credential=AKIA/\d{8}/eu-west-1/kms/aws4_request, SignedHeaders=content-type;host;x-amz-date;x-amz-security-token;x-amz-target, Signature=[0-9a-f]{64}$#', $r->header('Authorization')[0]);
        $this->assertSame(['kaku_tenant' => 'tenant-1'], json_decode($r->body(), true)['EncryptionContext']);
        $this->assertStringNotContainsString('secreto', $r->header('Authorization')[0]);

        // La clave de un cliente no se abre pidiéndola para otro.
        $this->expectExceptionMessage('InvalidCiphertextException');
        $wrapper->unwrap($wrapped, 'tenant-2');
    }

    public function test_pasar_de_la_clave_local_a_vault_sin_tocar_los_datos(): void
    {
        $a = $this->makeTenantWithData('a');
        $this->ctx()->run($a['tenant'], fn () => Customer::create(['name' => 'Ane', 'document_number' => 'X1234567L']));
        $raw = $this->ctx()->run($a['tenant'], fn () => DB::table('customers')->where('name', 'Ane')->value('document_number'));

        $this->fakeVault();
        $this->reload($this->vaultConfig());
        // Antes de reenvolver, la clave local se sigue abriendo (no hay corte de servicio).
        $this->assertSame('X1234567L', $this->ctx()->run($a['tenant'], fn () => Customer::where('name', 'Ane')->firstOrFail()->document_number));

        $this->artisan('tenancy:rewrap-keys')->assertSuccessful();
        $wrapped = Tenant::find($a['tenant']->id)->wrapped_key;
        $this->assertStringStartsWith('kms:vault:vault:v1:', $wrapped);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://vault.test:8200/v1/transit/encrypt/kaku-tenants');

        // Ya no depende de la clave local: con otra APP_KEY y sin TENANT_MASTER_KEY sigue abriéndose por Vault.
        $this->reload([...$this->vaultConfig(), 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertSame('X1234567L', $this->ctx()->run($a['tenant'], fn () => Customer::where('name', 'Ane')->firstOrFail()->document_number));
        $this->assertSame($raw, $this->ctx()->run($a['tenant'], fn () => DB::table('customers')->where('name', 'Ane')->value('document_number'))); // datos sin tocar
        $this->artisan('tenancy:rewrap-keys', ['--check' => true])->assertSuccessful();

        // Un token de Vault sin permiso: error claro, sin claves.
        $this->reload([...$this->vaultConfig(), 'tenancy.kms.vault.token' => 'malo']);
        $this->artisan('tenancy:rewrap-keys', ['--check' => true])->assertFailed();
    }

    public function test_rotar_la_clave_maestra_local(): void
    {
        $a = $this->makeTenantWithData('a');
        $this->ctx()->run($a['tenant'], fn () => Customer::create(['name' => 'Ane', 'document_number' => '12345678Z']));
        $old = 'base64:'.base64_encode(random_bytes(32));
        $new = 'base64:'.base64_encode(random_bytes(32));
        // En desarrollo la clave maestra era APP_KEY: pasa a $old con APP_KEY como anterior.
        $this->reload(['tenancy.master_key' => $old, 'tenancy.previous_master_keys' => [config('app.key')]]);
        $this->artisan('tenancy:rewrap-keys')->assertSuccessful();

        // Clave nueva sin la anterior: no abre.
        $this->reload(['tenancy.master_key' => $new]);
        $this->artisan('tenancy:rewrap-keys', ['--check' => true])->assertFailed();

        // Con la anterior en TENANT_MASTER_KEY_PREVIOUS se reenvuelve, y luego ya no hace falta.
        $this->reload(['tenancy.master_key' => $new, 'tenancy.previous_master_keys' => [$old]]);
        $this->artisan('tenancy:rewrap-keys')->assertSuccessful();
        $this->reload(['tenancy.master_key' => $new, 'tenancy.previous_master_keys' => []]);
        $this->assertSame('12345678Z', $this->ctx()->run($a['tenant'], fn () => Customer::where('name', 'Ane')->firstOrFail()->document_number));
    }

    public function test_configuracion_incompleta_o_desconocida(): void
    {
        $this->expectException(RuntimeException::class);
        $this->reload(['tenancy.key_wrapper' => 'aws', 'tenancy.kms.aws.key_id' => '']);
        app(KeyWrapper::class);
    }

    public function test_sin_clave_local_no_abre_lo_envuelto_en_local(): void
    {
        $wrapped = (new LocalKeyWrapper('base64:'.base64_encode(random_bytes(32)), 'x', false))->wrap('k', 't');
        $this->fakeVault();
        $kms = new KmsKeyWrapper(new \App\Tenancy\Encryption\Kms\VaultTransit('https://vault.test:8200', 's.token', 'kaku-tenants'));
        $this->expectExceptionMessage('clave maestra local');
        $kms->unwrap($wrapped, 't');
    }
}
