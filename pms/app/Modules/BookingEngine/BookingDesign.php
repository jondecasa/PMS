<?php

namespace App\Modules\BookingEngine;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Photos\UnitPhotos;
use App\Tenancy\Support\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Aspecto de la página de reservas de un alojamiento (properties.booking_design):
 * colores, tipo de letra, logo, imagen de portada, textos y datos de contacto.
 * Lo que no se configura toma el valor por defecto.
 */
class BookingDesign
{
    public const FONTS = ['sans' => 'Moderna (sin remates)', 'serif' => 'Clásica (con remates)'];
    public const LAYOUTS = ['list' => 'Lista con foto a la izquierda', 'grid' => 'Tarjetas en cuadrícula'];
    public const IMAGES = ['logo' => 600, 'hero' => 2000];

    public const DEFAULTS = [
        'primary' => '#3d5a48',     // cabecera, títulos y enlaces
        'accent' => '#e07b39',      // botones de reservar
        'background' => '#f4f1ec',  // fondo de la página
        'font' => 'sans',
        'layout' => 'list',
        'title' => null,            // titular de la portada (por defecto, el nombre del alojamiento)
        'subtitle' => null,
        'phone' => null,
        'email' => null,
        'website' => null,
        'logo' => null,             // fichero en el almacenamiento del cliente
        'hero' => null,
        'show_badges' => true,      // sellos de pago seguro bajo el resumen
    ];

    public function __construct(private TenantStorage $storage, private UnitPhotos $photos) {}

    /** @return array<string, mixed> */
    public function of(Property $p): array
    {
        return array_intersect_key(($p->booking_design ?? []) + self::DEFAULTS, self::DEFAULTS);
    }

    /** Lo que ve la página pública: con las URL de las imágenes en lugar de los ficheros. */
    public function public(Property $p): array
    {
        $d = $this->of($p);
        $d['logo'] = $d['logo'] ? $this->url($p, $d['logo']) : null;
        $d['hero'] = $d['hero'] ? $this->url($p, $d['hero']) : null;

        return $d;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        $color = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];

        return [
            'primary' => $color,
            'accent' => $color,
            'background' => $color,
            'font' => ['required', 'in:'.implode(',', array_keys(self::FONTS))],
            'layout' => ['required', 'in:'.implode(',', array_keys(self::LAYOUTS))],
            'title' => ['nullable', 'string', 'max:120'],
            'subtitle' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:160'],
            'website' => ['nullable', 'url:http,https', 'max:200'],
            'show_badges' => ['required', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(Property $p, array $data): void
    {
        $current = $this->of($p);
        $clean = array_intersect_key($data, array_flip(array_keys(self::rules())));
        $clean['show_badges'] = (bool) ($clean['show_badges'] ?? true);
        $p->forceFill(['booking_design' => [...$current, ...$clean]])->save();
    }

    /** Sube el logo o la portada (sustituye la anterior). */
    public function upload(Property $p, string $kind, UploadedFile $file): void
    {
        $encoded = $this->photos->encode($file, self::IMAGES[$kind]);
        $name = "{$kind}-".Str::lower(Str::random(12)).'.webp';
        $this->storage->put($this->path($p, $name), $encoded['bytes']);
        $this->forget($p, $kind);
        $p->forceFill(['booking_design' => [...$this->of($p), $kind => $name]])->save();
    }

    public function remove(Property $p, string $kind): void
    {
        $this->forget($p, $kind);
        $p->forceFill(['booking_design' => [...$this->of($p), $kind => null]])->save();
    }

    /** Contenido de una imagen del alojamiento, o null si no es suya o no está. */
    public function read(Property $p, string $file): ?string
    {
        if (! preg_match('/^(logo|hero)-[a-z0-9]{12}\.webp$/', $file) || ! in_array($file, [$this->of($p)['logo'], $this->of($p)['hero']], true)) {
            return null;
        }
        $path = $this->path($p, $file);

        return $this->storage->disk()->exists($this->storage->path($path)) ? $this->storage->get($path) : null;
    }

    public function url(Property $p, string $file): string
    {
        return "/booking-media/{$p->id}/{$file}";
    }

    private function forget(Property $p, string $kind): void
    {
        if ($old = $this->of($p)[$kind] ?? null) {
            $this->storage->delete($this->path($p, $old));
        }
    }

    private function path(Property $p, string $file): string
    {
        return "booking/{$p->id}/{$file}";
    }
}
