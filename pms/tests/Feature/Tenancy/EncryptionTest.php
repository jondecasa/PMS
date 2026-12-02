<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Reservations\Models\Guest;
use App\Tenancy\Encryption\TenantKeyring;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Barrera 4: documentos de identidad cifrados con la clave propia de cada cliente. */
class EncryptionTest extends TestCase
{
    private function addGuest(array $data, string $number = '48213765K'): Guest
    {
        return $this->ctx()->run($data['tenant'], fn () => Guest::create([
            'reservation_id' => $data['reservation']->id,
            'is_holder' => true,
            'first_name' => 'Lucía',
            'last_name' => 'Martín',
            'document_type' => 'DNI',
            'document_number' => $number,
            'birth_date' => '1988-04-12',
            'nationality' => 'ES',
        ]));
    }

    public function test_el_documento_se_guarda_cifrado_y_se_lee_en_claro(): void
    {
        $a = $this->makeTenantWithData('a');
        $guest = $this->addGuest($a);

        // SQL directo, como el cliente (con RLS, sin cliente activo no se vería la fila).
        $raw = $this->ctx()->run($a['tenant'], fn () => DB::table('guests')->where('id', $guest->id)->value('document_number'));
        $this->assertStringNotContainsString('48213765K', $raw);

        $this->ctx()->run($a['tenant'], function () use ($guest) {
            $this->assertSame('48213765K', Guest::find($guest->id)->document_number);
            $this->assertSame('1988-04-12', Guest::find($guest->id)->birth_date);
        });
    }

    public function test_el_dato_cifrado_de_un_cliente_no_se_descifra_con_la_clave_de_otro(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');
        $guestA = $this->addGuest($a, 'SECRETO-A');
        $guestB = $this->addGuest($b, 'SECRETO-B');

        // Simula una fuga a nivel de base de datos: el texto cifrado de A acaba en una fila de B.
        $cipherA = $this->ctx()->run($a['tenant'], fn () => DB::table('guests')->where('id', $guestA->id)->value('document_number'));
        $this->ctx()->run($b['tenant'], fn () => DB::table('guests')->where('id', $guestB->id)->update(['document_number' => $cipherA]));

        $this->expectException(DecryptException::class);
        $this->ctx()->run($b['tenant'], fn () => Guest::find($guestB->id)->document_number);
    }

    public function test_al_destruir_la_clave_los_datos_quedan_ilegibles(): void
    {
        $a = $this->makeTenantWithData('a');
        $guest = $this->addGuest($a);

        app(TenantKeyring::class)->destroy($a['tenant']);

        $this->expectException(\RuntimeException::class);
        $this->ctx()->run($a['tenant'], fn () => Guest::find($guest->id)->document_number);
    }

    public function test_los_datos_cifrados_no_salen_en_json(): void
    {
        $a = $this->makeTenantWithData('a');
        $guest = $this->addGuest($a);

        $json = $this->ctx()->run($a['tenant'], fn () => Guest::find($guest->id)->toJson());
        $this->assertStringNotContainsString('document_number', $json);
    }
}
