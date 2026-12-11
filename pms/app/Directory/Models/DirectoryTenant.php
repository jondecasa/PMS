<?php

namespace App\Directory\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de un cliente en el directorio global: solo sabe quién es y en
 * qué celda vive. Ningún dato operativo (reservas, huéspedes) sale de la celda.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $cell_id
 * @property string $status
 */
class DirectoryTenant extends Model
{
    use HasUuids;

    protected $connection = 'directory';
    protected $table = 'tenants';
    protected $guarded = [];
    protected $casts = ['past_due_since' => 'datetime'];

    public function cell(): BelongsTo
    {
        return $this->belongsTo(Cell::class);
    }
}
