<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitPhoto;
use App\Modules\Properties\Photos\UnitPhotos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Fotos de las unidades: alta, orden y borrado (configuración) y su descarga pública. */
class UnitPhotoController extends Controller
{
    public function __construct(private UnitPhotos $photos) {}

    public function store(Request $request, Unit $unit): RedirectResponse
    {
        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:'.UnitPhotos::MAX_PER_UNIT],
            'photos.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
        ], [
            'photos.*.mimes' => __('Las fotos tienen que ser JPG, PNG o WebP.'),
            'photos.*.max' => __('Cada foto puede ocupar como mucho 15 MB.'),
            'photos.*.uploaded' => __('No se ha podido subir la foto (¿ocupa más de lo permitido?).'),
        ]);

        try {
            $added = $this->photos->add($unit, $request->file('photos'));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['photos' => $e->getMessage()]);
        }

        return back()->with('success', trans_choice('{1} Foto añadida a :name.|[2,*] :count fotos añadidas a :name.', count($added), ['name' => $unit->name]));
    }

    public function move(Request $request, UnitPhoto $photo): RedirectResponse
    {
        $data = $request->validate(['direction' => ['required', 'in:up,down']]);
        $this->photos->move($photo, $data['direction']);

        return back();
    }

    public function destroy(UnitPhoto $photo): RedirectResponse
    {
        $this->photos->delete($photo);

        return back()->with('success', __('Foto borrada.'));
    }

    /**
     * Pública (la usa el motor de reservas): el id es un UUID imposible de
     * adivinar y la consulta solo ve las fotos del cliente de este dominio.
     */
    public function show(string $photo, ?string $size = null): Response
    {
        abort_unless(Str::isUuid($photo), 404);
        $model = UnitPhoto::find($photo) ?? abort(404);
        $bytes = $this->photos->read($model, $size === 'mini' ? 'thumb' : 'large') ?? abort(404);

        return response($bytes, 200, [
            'Content-Type' => 'image/webp',
            // Una foto nunca cambia: otra imagen es otra foto con otro id.
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
