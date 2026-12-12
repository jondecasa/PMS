<?php

namespace App\Tenancy\Transfer;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lo que hay que saber del esquema para trasladar un cliente: sus tablas
 * (las que tienen tenant_id), qué columnas se insertan, en qué orden y qué
 * referencias se rellenan después.
 *
 * - Las claves foráneas obligatorias marcan el orden de inserción.
 * - Las opcionales (todas sus columnas admiten NULL) se insertan vacías y se
 *   rellenan al final: así dan igual los ciclos (reserva ↔ factura) y las
 *   referencias a la misma tabla.
 * - Los usuarios tienen id numérico, que en la celda de destino será otro:
 *   las columnas de USER_COLUMNS se traducen al id nuevo.
 * - Las columnas cifradas con APP_KEY (no con la clave del cliente) viajan
 *   descifradas dentro del fichero cifrado y se cifran con la APP_KEY de destino.
 */
class TenantSchema
{
    /** Columnas que guardan el id de un usuario. Un test comprueba que no falta ninguna. */
    public const USER_COLUMNS = [
        'activity_log' => ['user_id'],
        'cash_movements' => ['user_id'],
        'cash_shifts' => ['user_id', 'closed_by'],
        'channel_messages' => ['user_id'],
        'charges' => ['created_by', 'voided_by'],
        'guest_email_logs' => ['user_id'],
        'guest_payments' => ['created_by'],
        'housekeeping_logs' => ['user_id'],
        'housekeeping_tasks' => ['user_id'],
        'invoices' => ['created_by'],
        'mail_messages' => ['user_id'],
        'payments' => ['user_id'],
        'property_user' => ['user_id'],
        'saved_cards' => ['revoked_by'],
        'users' => ['invited_by'],
        'whatsapp_messages' => ['user_id'],
    ];

    /** Columnas numéricas con «user» o «_by» en el nombre que no son ids de usuario. */
    private const NOT_USER_COLUMNS = ['users.two_factor_last_step'];

    /** Cifradas con APP_KEY (Crypt): viajan en claro dentro del fichero cifrado. */
    public const APP_KEY_COLUMNS = ['users' => ['two_factor_secret', 'two_factor_recovery_codes']];

    /** Tablas con id autonumérico: se insertan sin id y la celda de destino da uno nuevo. */
    public const SERIAL_TABLES = ['users', 'activity_log'];

    private ?array $tables = null;

    /** @return array<int, string> tablas del cliente en orden de inserción */
    public function order(): array
    {
        return array_keys($this->tables());
    }

    /** @return array<int, string> columnas que se insertan (sin las generadas ni el id autonumérico) */
    public function columns(string $table): array
    {
        return $this->tables()[$table]['columns'];
    }

    /** @return array<int, string> columnas de referencias opcionales, que se rellenan al final */
    public function deferred(string $table): array
    {
        return $this->tables()[$table]['deferred'];
    }

    public function hasId(string $table): bool
    {
        return $this->tables()[$table]['has_id'];
    }

    /**
     * Columnas que parecen ids de usuario y no están en USER_COLUMNS: si una
     * migración nueva añade una, el traslado se niega hasta declararla.
     *
     * @return array<int, string>
     */
    public function unknownUserColumns(): array
    {
        $known = [];
        foreach (self::USER_COLUMNS as $t => $cols) {
            foreach ($cols as $c) {
                $known[] = "{$t}.{$c}";
            }
        }
        $found = array_map(fn ($r) => "{$r->table_name}.{$r->column_name}", DB::select(
            "select c.table_name, c.column_name from information_schema.columns c
             where c.table_schema = current_schema() and c.data_type in ('bigint', 'integer')
               and (c.column_name like '%user%' or c.column_name like '%\\_by')
               and c.table_name in (select table_name from information_schema.columns where table_schema = current_schema() and column_name = 'tenant_id')"
        ));

        return array_values(array_diff($found, $known, self::NOT_USER_COLUMNS));
    }

    /** Última migración aplicada: origen y destino deben tener el mismo esquema. */
    public static function migration(): ?string
    {
        return DB::table('migrations')->orderByDesc('id')->value('migration');
    }

    private function tables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }

        $names = array_column(DB::select(
            "select c.table_name from information_schema.columns c join information_schema.tables t
               on t.table_name = c.table_name and t.table_schema = c.table_schema and t.table_type = 'BASE TABLE'
             where c.table_schema = current_schema() and c.column_name = 'tenant_id' order by 1"
        ), 'table_name');

        $columns = [];
        $nullable = [];
        foreach (DB::select(
            "select table_name, column_name, is_nullable from information_schema.columns
             where table_schema = current_schema() and is_generated = 'NEVER' order by table_name, ordinal_position"
        ) as $c) {
            if (! in_array($c->table_name, $names, true)) {
                continue;
            }
            if ($c->column_name === 'id' && in_array($c->table_name, self::SERIAL_TABLES, true)) {
                continue;
            }
            $columns[$c->table_name][] = $c->column_name;
            $nullable[$c->table_name][$c->column_name] = $c->is_nullable === 'YES';
        }

        // Claves foráneas entre tablas del cliente (y hacia users).
        $deps = array_fill_keys($names, []);
        $deferred = array_fill_keys($names, []);
        foreach (DB::select(
            "select con.conrelid::regclass::text as tbl, con.confrelid::regclass::text as ref,
                    array_to_json(array(select a.attname from unnest(con.conkey) k join pg_attribute a on a.attrelid = con.conrelid and a.attnum = k)) as cols
             from pg_constraint con where con.contype = 'f' and con.connamespace = current_schema()::regnamespace"
        ) as $fk) {
            if (! in_array($fk->tbl, $names, true) || ! in_array($fk->ref, $names, true)) {
                continue;
            }
            $cols = array_values(array_diff(json_decode($fk->cols, true), ['tenant_id']));
            $optional = $cols && array_reduce($cols, fn ($ok, $c) => $ok && ($nullable[$fk->tbl][$c] ?? false), true);
            if ($optional) {
                $deferred[$fk->tbl] = array_values(array_unique([...$deferred[$fk->tbl], ...$cols]));
            } elseif ($fk->tbl !== $fk->ref) {
                $deps[$fk->tbl][] = $fk->ref;
            } else {
                throw new RuntimeException("La tabla {$fk->tbl} se referencia a sí misma con una columna obligatoria: no se puede trasladar.");
            }
        }
        // Las columnas de usuario sin clave foránea también necesitan los usuarios antes.
        foreach (self::USER_COLUMNS as $t => $cols) {
            if ($t !== 'users' && isset($deps[$t])) {
                $deps[$t][] = 'users';
            }
        }
        $deferred['users'] = array_values(array_unique([...($deferred['users'] ?? []), 'invited_by']));

        // Orden topológico (estable, alfabético entre iguales).
        $ordered = [];
        $visiting = [];
        $visit = function (string $t) use (&$visit, &$ordered, &$visiting, $deps) {
            if (isset($ordered[$t])) {
                return;
            }
            if (isset($visiting[$t])) {
                throw new RuntimeException("Ciclo de claves foráneas obligatorias en {$t}: no se puede trasladar.");
            }
            $visiting[$t] = true;
            foreach (array_unique($deps[$t]) as $d) {
                $visit($d);
            }
            $ordered[$t] = true;
        };
        foreach ($names as $t) {
            $visit($t);
        }

        $this->tables = [];
        foreach (array_keys($ordered) as $t) {
            $this->tables[$t] = [
                'columns' => $columns[$t] ?? [],
                'deferred' => array_values(array_intersect($deferred[$t], $columns[$t] ?? [])),
                'has_id' => in_array('id', $columns[$t] ?? [], true) || in_array($t, self::SERIAL_TABLES, true),
            ];
        }

        return $this->tables;
    }
}
