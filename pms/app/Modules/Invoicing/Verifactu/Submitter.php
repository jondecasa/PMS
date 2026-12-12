<?php

namespace App\Modules\Invoicing\Verifactu;

use App\Modules\Invoicing\InvoicingError;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\TicketBai\Certificate;
use App\Modules\Properties\Models\LegalEntity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Remisión a la AEAT de los registros pendientes de una sociedad, en orden de
 * cadena y por lotes (hasta 1000), respetando el control de flujo: tras cada
 * envío hay que esperar TiempoEsperaEnvio segundos, salvo que ya haya un lote
 * completo esperando.
 *
 * Estados de cada registro tras la respuesta:
 *  - Correcto → accepted, con el CSV del envío.
 *  - AceptadoConErrores → accepted, con el error como aviso (queda registrado en la AEAT).
 *  - Incorrecto → rejected, con el código y la descripción de la AEAT. Si el
 *    rechazo es por duplicado de un registro que ya estaba aceptado, accepted.
 *  - Un SOAP Fault rechaza el envío entero: los registros siguen pendientes
 *    con el motivo y se reintenta más tarde.
 */
class Submitter
{
    /** Espera tras un envío rechazado entero (certificado, NIF no identificado…). */
    private const FAULT_WAIT = 900;

    /**
     * Envía lo pendiente. Devuelve los segundos que faltan para el siguiente
     * envío si aún queda algo, o null si no queda nada pendiente.
     */
    public function submit(LegalEntity $entity): ?int
    {
        $lock = Cache::lock("verifactu:send:{$entity->id}", 300);
        if (! $lock->get()) {
            return (int) config('verifactu.default_wait'); // otro proceso está enviando
        }
        try {
            return $this->run($entity);
        } finally {
            $lock->release();
        }
    }

    private function run(LegalEntity $entity): ?int
    {
        $pending = VerifactuRecord::with('invoice')->where('legal_entity_id', $entity->id)
            ->where('status', 'pending')->orderBy('sequence')->limit((int) config('verifactu.batch'))->get();
        if ($pending->isEmpty()) {
            return null;
        }

        if (config('verifactu.mode') === 'simulated') {
            foreach ($pending as $r) {
                $r->increment('attempts');
                $r->update(['status' => 'accepted', 'aeat_csv' => 'SIM'.strtoupper(Str::random(13)),
                    'aeat_response' => 'Aceptado (simulado: no se ha enviado a la AEAT).', 'sent_at' => now()]);
            }

            return $this->stillPending($entity) ? 0 : null;
        }

        // Control de flujo: se espera salvo que ya haya un lote completo.
        $next = Cache::get($this->nextKey($entity));
        if ($next && now()->getTimestamp() < $next && $pending->count() < (int) config('verifactu.batch')) {
            return $next - now()->getTimestamp();
        }

        $body = Envelope::body($entity, $pending);
        if ($errors = Envelope::validate($body)) {
            // Fallo nuestro: no se manda a la AEAT algo que no cumple su esquema.
            $message = __('No cumple el esquema de la AEAT: :errors', ['errors' => mb_substr(implode(' · ', $errors), 0, 900)]);
            $pending->each(fn ($r) => $r->update(['status' => 'rejected', 'aeat_response' => $message]));
            report(new RuntimeException("Verifactu {$entity->id}: {$message}"));

            return $this->stillPending($entity) ? 0 : null;
        }

        try {
            $this->assertReady();
            $result = Envelope::parse($this->post($entity, Envelope::request($entity, $pending)));
        } catch (InvoicingError $e) {
            // Configuración (certificado, datos del fabricante): se reintenta cuando esté.
            return $this->hold($entity, $pending, $e->getMessage(), self::FAULT_WAIT);
        } catch (RuntimeException $e) {
            report($e);

            return $this->hold($entity, $pending, __('Sin respuesta de la AEAT: se reintentará.'), (int) config('verifactu.default_wait'));
        }
        $wait = $result['wait'] ?? (int) config('verifactu.default_wait');

        if ($result['fault']) {
            return $this->hold($entity, $pending, __('Envío rechazado por la AEAT: :fault', ['fault' => mb_substr($result['fault'], 0, 900)]), self::FAULT_WAIT);
        }

        Cache::put($this->nextKey($entity), now()->getTimestamp() + $wait, $wait);
        $lines = collect($result['lines'])->keyBy(fn ($l) => $l['kind'].'|'.$l['number']);
        foreach ($pending as $r) {
            $line = $lines->get($r->kind.'|'.$r->invoice->number);
            $r->increment('attempts');
            if (! $line) {
                continue; // la AEAT no lo ha devuelto: sigue pendiente
            }
            $r->update([...$this->outcome($line, $result['csv']), 'sent_at' => now()]);
        }

        return $this->stillPending($entity) ? $wait : null;
    }

    /** Los registros siguen pendientes, con el motivo, hasta el próximo intento. */
    private function hold(LegalEntity $entity, $pending, string $message, int $wait): int
    {
        $pending->each(function ($r) use ($message) {
            $r->increment('attempts');
            $r->update(['aeat_response' => mb_substr($message, 0, 1000)]);
        });
        Cache::put($this->nextKey($entity), now()->getTimestamp() + $wait, $wait);

        return $wait;
    }

    /** @param  array{state: string, code: ?string, message: ?string, duplicate: ?string}  $line */
    private function outcome(array $line, ?string $csv): array
    {
        $error = trim(($line['code'] ? "[{$line['code']}] " : '').($line['message'] ?? ''));

        return match (true) {
            $line['state'] === 'Correcto' => ['status' => 'accepted', 'aeat_csv' => $csv, 'aeat_response' => __('Aceptado por la AEAT.')],
            $line['state'] === 'AceptadoConErrores' => ['status' => 'accepted', 'aeat_csv' => $csv, 'aeat_response' => __('Aceptado con errores: :error', ['error' => $error])],
            in_array($line['duplicate'], ['Correcta', 'AceptadaConErrores'], true) => ['status' => 'accepted', 'aeat_response' => __('Ya estaba registrado en la AEAT (:error).', ['error' => $error])],
            default => ['status' => 'rejected', 'aeat_response' => __('Rechazado por la AEAT: :error', ['error' => $error ?: $line['state']])],
        };
    }

    private function post(LegalEntity $entity, string $xml): string
    {
        $cert = Certificate::forEntity($entity);
        $url = config('verifactu.endpoints.'.config('verifactu.mode').'.'.($cert->isSeal() ? 'seal' : 'personal'))
            ?? throw new InvoicingError(__('Modo de Verifactu desconocido: :mode.', ['mode' => config('verifactu.mode')]));

        $pass = bin2hex(random_bytes(16));
        $pem = tempnam(sys_get_temp_dir(), 'vfac');
        file_put_contents($pem, $cert->pemBundle($pass));
        chmod($pem, 0600);
        try {
            $response = Http::withOptions(['cert' => [$pem, $pass]])
                ->timeout((int) config('verifactu.timeout'))
                ->withHeaders(['SOAPAction' => '""', 'Expect' => ''])
                ->withBody($xml, 'text/xml; charset=UTF-8')
                ->post($url);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Verifactu: sin conexión con la AEAT ('.$e->getMessage().')', 0, $e);
        } finally {
            @unlink($pem);
        }

        // Un Fault llega con HTTP 500 y cuerpo SOAP: se lee igual. Sin cuerpo, se reintenta.
        if ($response->status() >= 400 && ! str_contains($response->body(), 'Envelope')) {
            throw new RuntimeException('Verifactu: la AEAT respondió HTTP '.$response->status());
        }

        return $response->body();
    }

    /** En los modos reales, los datos del fabricante tienen que ser los de verdad. */
    private function assertReady(): void
    {
        $s = config('verifactu.software');
        if ($s['producer_tax_id'] === 'B00000000' || str_starts_with((string) $s['producer_name'], 'PENDIENTE')) {
            throw new InvoicingError(__('Faltan los datos del fabricante del software (VERIFACTU_PRODUCER_NAME y VERIFACTU_PRODUCER_NIF): no se envía nada a la AEAT hasta rellenarlos.'));
        }
    }

    private function stillPending(LegalEntity $entity): bool
    {
        return VerifactuRecord::where('legal_entity_id', $entity->id)->where('status', 'pending')->exists();
    }

    private function nextKey(LegalEntity $entity): string
    {
        return "verifactu:next:{$entity->id}";
    }
}
