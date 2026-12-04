<?php

namespace App\Modules\Properties\Photos;

use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitPhoto;
use App\Tenancy\Support\TenantStorage;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Fotos de las unidades: alta, orden y borrado.
 *
 * Cada foto subida se vuelve a codificar en WebP (grande hasta 1600 px y
 * miniatura de 480 px), girada según su EXIF. Así se quitan los metadatos
 * (cámara, GPS) y nunca se sirve el fichero tal cual llegó.
 */
class UnitPhotos
{
    public const MAX_PER_UNIT = 20;
    public const LARGE = 1600;
    public const THUMB = 480;
    /** Más píxeles que esto no se abre (evita agotar la memoria). */
    public const MAX_PIXELS = 40_000_000;

    public function __construct(private TenantStorage $storage) {}

    /**
     * @param  array<int, UploadedFile>  $files
     * @return array<int, UnitPhoto>
     */
    public function add(Unit $unit, array $files): array
    {
        if ($unit->photos()->count() + count($files) > self::MAX_PER_UNIT) {
            throw new InvalidArgumentException(__('Cada unidad puede tener como mucho :n fotos.', ['n' => self::MAX_PER_UNIT]));
        }

        $added = [];
        foreach ($files as $file) {
            $image = $this->open($file);
            $large = $this->fit($image, self::LARGE);
            $thumb = $this->fit($image, self::THUMB);
            $photo = UnitPhoto::create([
                    'unit_id' => $unit->id,
                    'sort' => (int) $unit->photos()->max('sort') + ($unit->photos()->exists() ? 1 : 0),
                    'width' => imagesx($large),
                    'height' => imagesy($large),
                    'size' => 0,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 160),
            ]);
            $bytes = $this->webp($large);
            $this->storage->put($photo->file(), $bytes);
            $this->storage->put($photo->file('thumb'), $this->webp($thumb));
            $photo->forceFill(['size' => strlen($bytes)])->save();
            $added[] = $photo;
        }

        return $added;
    }

    /**
     * Una imagen subida, reducida a  px y en WebP, sin metadatos (para
     * otras imágenes: el logo o la portada del motor de reservas).
     *
     * @return array{bytes: string, width: int, height: int}
     */
    public function encode(UploadedFile $file, int $max): array
    {
        $image = $this->fit($this->open($file), $max);

        return ['bytes' => $this->webp($image), 'width' => imagesx($image), 'height' => imagesy($image)];
    }

    /** Sube o baja una foto un puesto (la primera es la portada). */
    public function move(UnitPhoto $photo, string $direction): void
    {
        DB::transaction(function () use ($photo, $direction) {
            $photos = UnitPhoto::where('unit_id', $photo->unit_id)->orderBy('sort')->orderBy('created_at')->lockForUpdate()->get()->values();
            $i = $photos->search(fn (UnitPhoto $p) => $p->id === $photo->id);
            $j = $direction === 'up' ? $i - 1 : $i + 1;
            if ($i === false || $j < 0 || $j >= $photos->count()) {
                return;
            }
            $order = $photos->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            foreach (array_values($order) as $n => $p) {
                if ($p->sort !== $n) {
                    $p->forceFill(['sort' => $n])->save();
                }
            }
        });
    }

    public function delete(UnitPhoto $photo): void
    {
        $photo->delete();
        foreach (UnitPhoto::SIZES as $size) {
            $this->storage->delete($photo->file($size));
        }
        // Se renumera para que la portada siga siendo la 0.
        foreach (UnitPhoto::where('unit_id', $photo->unit_id)->orderBy('sort')->orderBy('created_at')->get()->values() as $n => $p) {
            if ($p->sort !== $n) {
                $p->forceFill(['sort' => $n])->save();
            }
        }
    }

    /** Borra las fotos de una unidad que se va a borrar. */
    public function deleteAll(Unit $unit): void
    {
        $unit->photos()->get()->each(function (UnitPhoto $p) {
            $p->delete();
            foreach (UnitPhoto::SIZES as $size) {
                $this->storage->delete($p->file($size));
            }
        });
    }

    /** Contenido de un tamaño de la foto, o null si el fichero no está. */
    public function read(UnitPhoto $photo, string $size): ?string
    {
        $path = $photo->file($size);

        return $this->storage->disk()->exists($this->storage->path($path)) ? $this->storage->get($path) : null;
    }

    private function open(UploadedFile $file): GdImage
    {
        $info = @getimagesize($file->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new InvalidArgumentException(__(':name no es una imagen JPG, PNG o WebP.', ['name' => $file->getClientOriginalName()]));
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException(__(':name es demasiado grande (más de 40 megapíxeles).', ['name' => $file->getClientOriginalName()]));
        }

        $image = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file->getRealPath()),
            IMAGETYPE_PNG => @imagecreatefrompng($file->getRealPath()),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file->getRealPath()),
        };
        if (! $image) {
            throw new InvalidArgumentException(__('No se ha podido leer :name.', ['name' => $file->getClientOriginalName()]));
        }

        return $info[2] === IMAGETYPE_JPEG ? $this->orient($image, $file->getRealPath()) : $image;
    }

    /** Gira la foto según la orientación EXIF del móvil o la cámara. */
    private function orient(GdImage $image, string $path): GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };
        return $rotated ?: $image;
    }

    /** Copia reducida para que el lado mayor no pase de $max (no amplía). */
    private function fit(GdImage $image, int $max): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    private function webp(GdImage $image): string
    {
        ob_start();
        imagewebp($image, null, 82);

        return (string) ob_get_clean();
    }
}
