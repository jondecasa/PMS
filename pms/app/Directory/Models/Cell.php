<?php

namespace App\Directory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una celda: instalación completa del PMS que aloja a un grupo de clientes.
 *
 * @property string $id
 * @property string $base_url
 * @property string $status
 * @property int $capacity
 * @property bool $dedicated
 */
class Cell extends Model
{
    public const OPEN = 'open';
    public const FULL = 'full';
    public const DRAINING = 'draining';
    public const CLOSED = 'closed';

    protected $connection = 'directory';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = ['dedicated' => 'boolean', 'capacity' => 'integer'];

    public function tenants(): HasMany
    {
        return $this->hasMany(DirectoryTenant::class, 'cell_id');
    }

    public function acceptsNewTenants(): bool
    {
        return $this->status === self::OPEN && ! $this->dedicated;
    }
}
