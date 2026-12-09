<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Models\Customer;
use App\Modules\Loyalty\Loyalty;
use App\Modules\Loyalty\Models\LoyaltyClub;
use App\Modules\Loyalty\Models\LoyaltyLevel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Configuración → Club de clientes: el club, sus niveles y quién está en cada uno. */
class LoyaltyController extends Controller
{
    public function __construct(private Loyalty $loyalty) {}

    /** Datos de la pestaña (prop diferida de Configuración). */
    public static function data(): array
    {
        $loyalty = app(Loyalty::class);
        $club = $loyalty->club();
        $counts = Customer::whereNotNull('loyalty_level_id')->groupBy('loyalty_level_id')->selectRaw('loyalty_level_id, count(*) as n')->pluck('n', 'loyalty_level_id');

        return [
            'club' => [...$club->only('enabled', 'name', 'period_months', 'show_in_booking', 'description'), 'exists' => $club->exists],
            'levels' => $loyalty->levels()->map(fn (LoyaltyLevel $l) => [
                ...$l->only('id', 'name', 'color', 'sort', 'min_stays', 'min_nights', 'min_spent', 'match', 'discount_percent', 'benefits'),
                'members' => (int) ($counts[$l->id] ?? 0),
            ])->values(),
            'locked' => Customer::where('loyalty_locked', true)->count(),
            'periods' => LoyaltyClub::PERIODS,
            'match' => collect(LoyaltyLevel::MATCH)->map(fn ($v) => __($v)),
        ];
    }

    public function saveClub(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'name' => ['required', 'string', 'max:80'],
            'period_months' => ['nullable', Rule::in(LoyaltyClub::PERIODS)],
            'show_in_booking' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $club = LoyaltyClub::firstOrNew();
        $club->fill($data)->save();
        // Al activarlo (o cambiar el periodo) cada cliente queda en su nivel.
        $n = $this->loyalty->recalc();

        return back()->with('success', $club->enabled
            ? __('Club guardado. :up clientes han entrado o subido de nivel y :down han bajado.', ['up' => $n['up'], 'down' => $n['down']])
            : __('Club guardado. Está desactivado: no se aplican niveles ni descuentos.'));
    }

    public function storeLevel(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules());
        LoyaltyLevel::create($data + ['sort' => (int) LoyaltyLevel::max('sort') + 1]);
        $n = $this->loyalty->recalc();

        return back()->with('success', __('Nivel :name creado. :up clientes han entrado en él o en otro nivel.', ['name' => $data['name'], 'up' => $n['up']]));
    }

    public function updateLevel(Request $request, LoyaltyLevel $level): RedirectResponse
    {
        $level->update($request->validate($this->rules()));
        $this->loyalty->recalc();

        return back()->with('success', __('Nivel :name guardado.', ['name' => $level->name]));
    }

    /** Sube o baja un nivel en el orden (de menor a mayor). */
    public function move(Request $request, LoyaltyLevel $level): RedirectResponse
    {
        $dir = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];
        DB::transaction(function () use ($level, $dir) {
            $levels = $this->loyalty->levels()->values();
            $i = $levels->search(fn ($l) => $l->id === $level->id);
            $j = $dir === 'up' ? $i - 1 : $i + 1;
            if ($i === false || $j < 0 || $j >= $levels->count()) {
                return;
            }
            $order = $levels->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            foreach ($order as $k => $l) {
                $l->forceFill(['sort' => $k])->save();
            }
        });
        $this->loyalty->recalc();

        return back();
    }

    public function destroyLevel(LoyaltyLevel $level): RedirectResponse
    {
        DB::transaction(function () use ($level) {
            // Los clientes fijados a mano en este nivel vuelven al automático.
            Customer::where('loyalty_level_id', $level->id)->update(['loyalty_level_id' => null, 'loyalty_locked' => false, 'loyalty_since' => null]);
            $level->delete();
        });
        $this->loyalty->recalc();

        return back()->with('success', __('Nivel :name borrado.', ['name' => $level->name]));
    }

    public function recalc(): RedirectResponse
    {
        $n = $this->loyalty->recalc();

        return back()->with('success', __('Niveles recalculados: :up suben y :down bajan.', ['up' => $n['up'], 'down' => $n['down']]));
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'min_stays' => ['required', 'integer', 'min:0', 'max:999'],
            'min_nights' => ['required', 'integer', 'min:0', 'max:9999'],
            'min_spent' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'match' => ['required', Rule::in(array_keys(LoyaltyLevel::MATCH))],
            'discount_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'benefits' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
