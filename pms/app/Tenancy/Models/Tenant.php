<?php

namespace App\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Copia local, en la celda, del cliente registrado en el directorio.
 * Comparte el mismo UUID. Guarda su clave de datos envuelta por la clave maestra.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $status
 * @property string|null $wrapped_key
 */
class Tenant extends Model
{
    public const ACTIVE = 'active';

    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['wrapped_key'];

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
