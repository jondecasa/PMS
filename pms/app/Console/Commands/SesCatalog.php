<?php

namespace App\Console\Commands;

use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Ses\Codes;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\SesException;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Consulta las tablas maestras de SES.Hospedajes con las credenciales de una
 * sociedad, para comprobar los códigos de App\Modules\Ses\Codes.
 */
class SesCatalog extends Command
{
    protected $signature = 'ses:catalogo {slug : cliente} {entity : NIF de la sociedad} {tabla? : SEXO, TIPO_DOCUMENTO, TIPO_PAGO, TIPO_PARENTESCO... (vacío = lista de tablas)}';

    protected $description = 'Consulta un catálogo de SES.Hospedajes (modo pruebas o producción)';

    public function handle(SesClient $client, TenantContext $context): int
    {
        $tenant = Tenant::where('slug', $this->argument('slug'))->first();
        if (! $tenant) {
            $this->error('No existe ese cliente.');

            return self::FAILURE;
        }

        return $context->run($tenant, function () use ($client) {
            $entity = LegalEntity::where('tax_id', $this->argument('entity'))->first();
            if (! $entity) {
                $this->error('No existe una sociedad con ese NIF en el cliente.');

                return self::FAILURE;
            }
            try {
                $rows = $client->catalog($entity, $this->argument('tabla'));
            } catch (SesException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $used = array_merge(array_values(Codes::DOCUMENT), array_values(Codes::SEX), array_keys(Codes::KINSHIP),
                [Codes::PAYMENT_CASH, Codes::PAYMENT_CARD, Codes::PAYMENT_PLATFORM, Codes::PAYMENT_AT_DESTINATION]);
            $this->table(['Código', 'Descripción', 'Usado en Kaku'], collect($rows)
                ->map(fn ($desc, $code) => [$code, $desc, in_array($code, $used, true) ? 'sí' : ''])->values()->all());

            return self::SUCCESS;
        });
    }
}
