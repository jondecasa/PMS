<?php

namespace App\Modules\Invoicing\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Registros fiscales inmutables: tras crearse solo pueden cambiar los campos
 * de estado indicados en $mutable, y nunca borrarse. La normativa exige que
 * lo emitido no se altere: las correcciones van en documentos nuevos.
 */
trait Immutable
{
    public static function bootImmutable(): void
    {
        static::updating(function (Model $m) {
            $changed = array_keys($m->getDirty());
            $forbidden = array_diff($changed, [...$m->mutable ?? [], 'updated_at']);
            if ($forbidden) {
                throw new LogicException(class_basename($m).' es inmutable: no se puede cambiar '.implode(', ', $forbidden).'.');
            }
        });

        static::deleting(function (Model $m) {
            throw new LogicException(class_basename($m).' no se puede borrar.');
        });
    }
}
