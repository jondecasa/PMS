<?php

namespace App\Modules\Properties\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foto de una unidad. Los ficheros (grande y miniatura, en WebP) están en el
 * almacenamiento del cliente; se sirven por /photos/{id} (público: los usa el
 * motor de reservas) y se borran con la foto (UnitPhotos::delete).
 *
 * @property string $unit_id
 * @property int $sort  0 = portada
 */
class UnitPhoto extends Model
{
    use BelongsToTenant, HasUuids;

    public const SIZES = ['large', 'thumb'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['sort' => 'integer', 'width' => 'integer', 'height' => 'integer', 'size' => 'integer'];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** Ruta del fichero dentro del almacenamiento del cliente. */
    public function file(string $size = 'large'): string
    {
        return "fotos/{$this->unit_id}/{$this->id}".($size === 'thumb' ? '-mini' : '').'.webp';
    }

    public function url(string $size = 'large'): string
    {
        return '/photos/'.$this->id.($size === 'thumb' ? '/mini' : '');
    }

    /** @return array{id: string, url: string, thumb: string, width: int, height: int} */
    public function toPublic(): array
    {
        return ['id' => $this->id, 'url' => $this->url(), 'thumb' => $this->url('thumb'), 'width' => $this->width, 'height' => $this->height];
    }
}
