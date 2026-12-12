<?php

namespace App\Tenancy\Transfer;

use App\Models\User;
use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Traslado de un cliente entre celdas:
 *
 * 1. export (celda de origen): todas sus filas, sus tokens de API y sus
 *    ficheros, en un fichero cifrado con una clave de un solo uso. Va también
 *    su clave de datos, así que lo cifrado con ella viaja tal cual.
 * 2. import (celda de destino): lo inserta en una transacción, traduce los
 *    ids de usuario y envuelve la clave de datos con la clave maestra (o el
 *    KMS) de la celda de destino. El cliente queda «moving» hasta que el
 *    directorio cambia la ruta.
 * 3. purge (celda de origen, tras el cambio): borra sus filas y ficheros y
 *    destruye su clave.
 */
class TenantTransfer
{
    public const MOVING = 'moving';

    private const BATCH = 500;

    private const FILE_PART = 1048576; // 1 MB

    private const KEY_CHECK = 'kaku-key-check';

    public function __construct(private TenantSchema $schema, private TenantKeyring $keyring, private TenantContext $context) {}

    /** @return array<string, int> filas por tabla */
    public function export(Tenant $tenant, string $path, string $key): array
    {
        if ($unknown = $this->schema->unknownUserColumns()) {
            throw new RuntimeException('Hay columnas con ids de usuario sin declarar en TenantSchema::USER_COLUMNS: '.implode(', ', $unknown));
        }
        if ($tenant->status !== self::MOVING) {
            throw new RuntimeException('Antes de exportar, el cliente tiene que estar bloqueado («moving»).');
        }

        $bundle = Bundle::create($path, $key);
        try {
            $dataKey = $this->keyring->dataKey($tenant->id);
            $bundle->write([
                't' => 'manifest',
                'format' => 1,
                'tenant' => $tenant->only('id', 'slug', 'name'),
                'source_cell' => config('cells.id'),
                'exported_at' => now()->toIso8601String(),
                'migration' => TenantSchema::migration(),
                'data_key' => base64_encode($dataKey),
                'key_check' => (new Encrypter($dataKey, config('tenancy.cipher')))->encryptString(self::KEY_CHECK),
            ]);

            return $this->context->run($tenant, function () use ($bundle, $tenant) {
                $counts = [];
                foreach ($this->schema->order() as $table) {
                    $columns = $this->schema->columns($table);
                    if (in_array($table, TenantSchema::SERIAL_TABLES, true)) {
                        $columns[] = 'id';
                    }
                    $query = DB::table($table)->where('tenant_id', $tenant->id)->select($columns);
                    $this->schema->hasId($table) ? $query->orderBy('id') : $query->orderBy($columns[0]);
                    $counts[$table] = 0;
                    $batch = [];
                    foreach ($query->cursor() as $row) {
                        $row = (array) $row;
                        foreach (TenantSchema::APP_KEY_COLUMNS[$table] ?? [] as $c) {
                            $row[$c] = $row[$c] === null ? null : Crypt::decryptString($row[$c]);
                        }
                        $batch[] = $row;
                        $counts[$table]++;
                        if (count($batch) === self::BATCH) {
                            $bundle->write(['t' => 'rows', 'table' => $table, 'rows' => $batch]);
                            $batch = [];
                        }
                    }
                    if ($batch) {
                        $bundle->write(['t' => 'rows', 'table' => $table, 'rows' => $batch]);
                    }
                }

                // Tokens de API de sus usuarios (la tabla no es del cliente: va aparte).
                $tokens = DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())
                    ->whereIn('tokenable_id', DB::table('users')->where('tenant_id', $tenant->id)->pluck('id'))
                    ->get()->map(fn ($t) => collect((array) $t)->except('id')->all())->all();
                if ($tokens) {
                    $bundle->write(['t' => 'tokens', 'rows' => $tokens]);
                }

                // Ficheros (documentos escaneados, PDF), en trozos de 1 MB.
                $disk = Storage::disk('local');
                $files = $disk->allFiles("tenants/{$tenant->id}");
                foreach ($files as $file) {
                    $contents = (string) $disk->get($file);
                    $relative = substr($file, strlen("tenants/{$tenant->id}/"));
                    $parts = max(1, (int) ceil(strlen($contents) / self::FILE_PART));
                    for ($i = 0; $i < $parts; $i++) {
                        $bundle->write(['t' => 'file', 'path' => $relative, 'last' => $i === $parts - 1,
                            'data' => base64_encode(substr($contents, $i * self::FILE_PART, self::FILE_PART))]);
                    }
                }

                $bundle->write(['t' => 'end', 'counts' => $counts, 'tokens' => count($tokens), 'files' => count($files)]);

                return $counts;
            });
        } finally {
            $bundle->close();
        }
    }

    /**
     * Mira el fichero sin importarlo: cliente, celda de origen y si encaja con
     * esta celda (mismo esquema, cliente que no existe aquí).
     */
    public function inspect(string $path, string $key): array
    {
        $bundle = Bundle::open($path, $key);
        try {
            $manifest = $bundle->records()->current();
        } finally {
            $bundle->close();
        }
        if (($manifest['t'] ?? null) !== 'manifest' || ($manifest['format'] ?? null) !== 1) {
            throw new RuntimeException('Formato de traslado no soportado.');
        }

        return $manifest;
    }

    public function import(string $path, string $key): Tenant
    {
        $bundle = Bundle::open($path, $key);
        $records = $bundle->records();
        $manifest = $records->current();
        if (($manifest['t'] ?? null) !== 'manifest' || ($manifest['format'] ?? null) !== 1) {
            throw new RuntimeException('Formato de traslado no soportado.');
        }
        $t = $manifest['tenant'];
        if ($manifest['migration'] !== TenantSchema::migration()) {
            throw new RuntimeException("El esquema no coincide: el origen está en {$manifest['migration']} y esta celda en ".TenantSchema::migration().'. Actualiza las dos celdas a la misma versión.');
        }
        if (Tenant::whereKey($t['id'])->orWhere('slug', $t['slug'])->exists()) {
            throw new RuntimeException("El cliente {$t['slug']} ya existe en esta celda.");
        }
        $dataKey = base64_decode($manifest['data_key']);
        if ((new Encrypter($dataKey, config('tenancy.cipher')))->decryptString($manifest['key_check']) !== self::KEY_CHECK) {
            throw new RuntimeException('La clave de datos del fichero no es válida.');
        }

        $dir = "tenants/{$t['id']}";
        $disk = Storage::disk('local');
        try {
            $tenant = DB::transaction(function () use ($t, $dataKey, $records, $disk, $dir) {
                $tenant = Tenant::create(['id' => $t['id'], 'slug' => $t['slug'], 'name' => $t['name'], 'status' => self::MOVING]);
                $this->keyring->store($tenant, $dataKey);

                $this->context->run($tenant, function () use ($records, $disk, $dir) {
                    $users = [];     // id en origen => id aquí
                    $later = [];     // [tabla, id en origen o aquí, columnas]
                    $counts = [];
                    $tokens = 0;
                    $files = 0;
                    $pending = [];   // trozos de fichero
                    $end = null;
                    $records->next();
                    for (; $records->valid(); $records->next()) {
                        $r = $records->current();
                        if ($end) {
                            throw new RuntimeException('Hay datos después del final del fichero.');
                        }
                        match ($r['t']) {
                            'rows' => $this->insertRows($r['table'], $r['rows'], $users, $later, $counts),
                            'tokens' => $tokens += $this->insertTokens($r['rows'], $users),
                            'file' => $this->collectFile($r, $pending, $disk, $dir, $files),
                            'end' => $end = $r,
                            default => throw new RuntimeException("Registro desconocido en el fichero: {$r['t']}"),
                        };
                    }
                    if (! $end) {
                        throw new RuntimeException('El fichero de traslado está incompleto (falta el final).');
                    }

                    // Referencias opcionales, ya con todas las filas dentro.
                    foreach ($later as [$table, $id, $values]) {
                        foreach (TenantSchema::USER_COLUMNS[$table] ?? [] as $c) {
                            if (isset($values[$c])) {
                                $values[$c] = $users[$values[$c]] ?? null; // un usuario que ya no existía queda vacío
                            }
                        }
                        DB::table($table)->where('id', $table === 'users' ? $users[$id] : $id)->update($values);
                    }

                    $expected = array_filter($end['counts']);
                    if ($expected != array_filter($counts) || $end['tokens'] !== $tokens || $end['files'] !== $files) {
                        throw new RuntimeException('Lo importado no cuadra con el fichero: '.json_encode(['fichero' => $end, 'importado' => $counts]));
                    }
                });

                return $tenant;
            });
        } catch (\Throwable $e) {
            $disk->deleteDirectory($dir);
            $this->keyring->flush();
            throw $e;
        } finally {
            $bundle->close();
        }

        return $tenant;
    }

    /**
     * Borra de esta celda un cliente ya trasladado: filas, tokens, sesiones,
     * ficheros y su clave (sin ella, cualquier copia de seguridad antigua de
     * sus datos cifrados queda ilegible).
     *
     * @return int filas borradas
     */
    public function purge(Tenant $tenant): int
    {
        if ($tenant->status !== self::MOVING) {
            throw new RuntimeException('Solo se borra un cliente bloqueado para el traslado («moving»).');
        }

        $deleted = $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
            $order = $this->schema->order();
            foreach ($order as $table) {
                if ($cols = $this->schema->deferred($table)) {
                    DB::table($table)->where('tenant_id', $tenant->id)->update(array_fill_keys($cols, null));
                }
            }
            $userIds = DB::table('users')->where('tenant_id', $tenant->id)->pluck('id');
            $n = 0;
            foreach (array_reverse($order) as $table) {
                $n += DB::table($table)->where('tenant_id', $tenant->id)->delete();
            }
            DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->whereIn('tokenable_id', $userIds)->delete();
            DB::table('sessions')->whereIn('user_id', $userIds)->delete();

            return $n;
        }));

        Storage::disk('local')->deleteDirectory("tenants/{$tenant->id}");
        $this->keyring->destroy($tenant);
        $tenant->delete();

        return $deleted;
    }

    private function insertRows(string $table, array $rows, array &$users, array &$later, array &$counts): void
    {
        if (! in_array($table, $this->schema->order(), true)) {
            throw new RuntimeException("La tabla {$table} no existe en esta celda.");
        }
        $columns = $this->schema->columns($table);
        $deferred = $this->schema->deferred($table);
        $userCols = array_diff(TenantSchema::USER_COLUMNS[$table] ?? [], $deferred);
        $serial = in_array($table, TenantSchema::SERIAL_TABLES, true);
        $batch = [];
        foreach ($rows as $row) {
            foreach (TenantSchema::APP_KEY_COLUMNS[$table] ?? [] as $c) {
                $row[$c] = $row[$c] === null ? null : Crypt::encryptString($row[$c]);
            }
            foreach ($userCols as $c) {
                if ($row[$c] !== null) {
                    $row[$c] = $users[$row[$c]] ?? null; // un usuario que ya no existía queda vacío
                }
            }
            $values = array_filter(array_intersect_key($row, array_flip($deferred)), fn ($v) => $v !== null);
            foreach ($deferred as $c) {
                $row[$c] = null;
            }
            $oldId = $row['id'] ?? null;
            $insert = array_intersect_key($row, array_flip($columns));
            if ($values) {
                if ($oldId === null || ($serial && $table !== 'users')) {
                    throw new RuntimeException("La tabla {$table} tiene referencias opcionales y no tiene id propio: no se puede trasladar.");
                }
                $later[] = [$table, $oldId, $values];
            }
            if ($serial) {
                $newId = DB::table($table)->insertGetId($insert);
                if ($table === 'users') {
                    $users[$oldId] = $newId;
                }
            } else {
                $batch[] = $insert;
            }
        }
        foreach (array_chunk($batch, 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
        $counts[$table] = ($counts[$table] ?? 0) + count($rows);
    }

    private function insertTokens(array $rows, array $users): int
    {
        foreach ($rows as $row) {
            $row['tokenable_id'] = $users[$row['tokenable_id']] ?? throw new RuntimeException('Token de un usuario que no está en el fichero.');
            DB::table('personal_access_tokens')->insert($row);
        }

        return count($rows);
    }

    private function collectFile(array $r, array &$pending, $disk, string $dir, int &$files): void
    {
        $path = (string) $r['path'];
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, '\\')) {
            throw new RuntimeException("Ruta de fichero no válida en el traslado: {$path}");
        }
        $pending[$path] = ($pending[$path] ?? '').base64_decode($r['data']);
        if ($r['last']) {
            $disk->put("{$dir}/{$path}", $pending[$path]);
            unset($pending[$path]);
            $files++;
        }
    }
}
