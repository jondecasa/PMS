<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Cash\CashDrawer;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Caja por turno y usuario: apertura con fondo, entradas y salidas, cierre con
 * recuento y descuadre, e informe Z de cada turno. Cada uno ve y cierra su
 * caja; quien ve informes ve todos los turnos y puede cerrar el de otro.
 */
class CashController extends Controller
{
    public function __construct(private CashDrawer $drawer, private PropertyAccess $access) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $manager = $user->can('reports.view');
        $ids = $this->access->scopeIds($request);
        $allowed = $this->access->allowed($user);
        $flags = Property::whereIn('id', $allowed->pluck('id'))->pluck('require_cash_shift', 'id');

        $open = CashShift::with('user:id,name', 'property:id,name')->whereNull('closed_at')->whereIn('property_id', $ids)
            ->when(! $manager, fn ($q) => $q->where('user_id', $user->id))->orderBy('opened_at')->get();
        $history = CashShift::with('user:id,name', 'property:id,name', 'closer:id,name')->whereNotNull('closed_at')->whereIn('property_id', $ids)
            ->when(! $manager, fn ($q) => $q->where('user_id', $user->id))->latest('closed_at')->limit(60)->get();

        $detail = null;
        if ($id = $request->query('shift')) {
            $shift = CashShift::with('user:id,name', 'property:id,name', 'closer:id,name')->whereIn('property_id', $this->access->allowedIds($user))->find($id);
            abort_unless($shift && $this->mayHandle($request, $shift), 404);
            $detail = $this->shift($shift, true);
        }

        return Inertia::render('Cash', [
            'properties' => $allowed->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'require_cash_shift' => (bool) ($flags[$p->id] ?? false),
                'suggested_float' => $this->drawer->suggestedFloat($p->id),
                'mine' => (bool) $open->first(fn ($s) => $s->property_id === $p->id && $s->user_id === $user->id),
            ])->values(),
            'selected' => $this->access->selected($request),
            'open' => $open->map(fn ($s) => $this->shift($s, true) + ['mine' => $s->user_id === $user->id])->values(),
            'history' => $history->map(fn ($s) => $this->shift($s, false))->values(),
            'detail' => $detail,
            'denominations' => CashShift::DENOMINATIONS,
            'methods' => array_map(fn ($l) => __($l), Payment::METHODS),
            'manager' => $manager,
            'can_settings' => $user->can('settings'),
        ]);
    }

    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'opening_float' => ['required', 'numeric', 'min:0', 'max:100000'],
        ]);
        $this->access->assert($request->user(), $data['property_id']);
        $p = Property::findOrFail($data['property_id']);
        $this->drawer->open($p, $request->user(), number_format((float) $data['opening_float'], 2, '.', ''));

        return back()->with('success', __('Caja abierta en :property.', ['property' => $p->name]));
    }

    public function movement(Request $request, CashShift $shift): RedirectResponse
    {
        abort_unless($this->mayHandle($request, $shift), 404);
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out'])],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'concept' => ['required', 'string', 'max:160'],
        ]);
        $amount = number_format((float) $data['amount'], 2, '.', '');
        $this->drawer->movement($shift, $data['type'] === 'out' ? '-'.$amount : $amount, $data['concept'], $request->user()->id);

        return back()->with('success', $data['type'] === 'out' ? __('Salida de caja apuntada.') : __('Entrada de caja apuntada.'));
    }

    public function close(Request $request, CashShift $shift): RedirectResponse
    {
        abort_unless($this->mayHandle($request, $shift), 404);
        $data = $request->validate([
            'counted_cash' => ['nullable', 'required_without:count_detail', 'numeric', 'min:0', 'max:1000000'],
            'count_detail' => ['nullable', 'array'],
            'count_detail.*' => ['integer', 'min:0', 'max:100000'],
            'counted_card' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $fmt = fn ($v) => $v === null || $v === '' ? null : number_format((float) $v, 2, '.', '');
        $detail = array_filter($data['count_detail'] ?? [], fn ($n) => (int) $n > 0) ?: null;
        $s = $this->drawer->close($shift, $fmt($data['counted_cash'] ?? null), $detail, $fmt($data['counted_card'] ?? null), $data['notes'] ?? null, $request->user());

        $diff = (float) $s->difference;

        return redirect('/cash?shift='.$s->id)->with($diff == 0 ? 'success' : 'error', $diff == 0
            ? __('Caja cerrada sin descuadre.')
            : __('Caja cerrada con un descuadre de :amount €.', ['amount' => number_format($diff, 2, ',', '.')]));
    }

    public function settings(Request $request, Property $property): RedirectResponse
    {
        $this->access->assert($request->user(), $property->id);
        $data = $request->validate(['require_cash_shift' => ['required', 'boolean']]);
        $property->forceFill($data)->save();

        return back()->with('success', __('Ajustes de caja guardados.'));
    }

    /** El propio turno, o cualquiera si ve informes. */
    private function mayHandle(Request $request, CashShift $shift): bool
    {
        return $shift->user_id === $request->user()->id || $request->user()->can('reports.view');
    }

    /** @return array<string, mixed> */
    private function shift(CashShift $s, bool $full): array
    {
        $base = [
            'id' => $s->id, 'property' => $s->property?->name, 'property_id' => $s->property_id,
            'user' => $s->user?->name, 'closer' => $s->closer?->name,
            'opened_at' => $s->opened_at->toIso8601String(), 'closed_at' => $s->closed_at?->toIso8601String(),
            'opening_float' => (string) $s->opening_float,
            'expected_cash' => $s->expected_cash !== null ? (string) $s->expected_cash : null,
            'counted_cash' => $s->counted_cash !== null ? (string) $s->counted_cash : null,
            'difference' => $s->difference !== null ? (string) $s->difference : null,
            'counted_card' => $s->counted_card !== null ? (string) $s->counted_card : null,
            'totals' => $s->totals, 'count_detail' => $s->count_detail, 'notes' => $s->notes,
        ];
        if (! $full) {
            return $base;
        }
        $summary = $this->drawer->summary($s);
        if (! $s->isOpen()) {
            // Cerrado: manda lo que quedó fijado al cerrar.
            $summary['totals'] = $s->totals ?? [];
            $summary['expected_cash'] = (string) $s->expected_cash;
        }

        return $base + [
            'summary' => $summary,
            'payments' => $s->payments()->with('reservation:id,holder_name,unit_id', 'reservation.unit:id,name', 'user:id,name', 'invoice:id,number,customer_name')->orderBy('paid_at')->get()
                ->map(fn ($p) => [
                    'id' => $p->id, 'amount' => (string) $p->amount, 'method' => $p->method, 'paid_at' => $p->paid_at->toIso8601String(),
                    'holder' => $p->reservation?->holder_name ?? ($p->invoice ? __('Venta TPV').($p->invoice->customer_name ? ' · '.$p->invoice->customer_name : '') : null),
                    'unit' => $p->reservation?->unit?->name, 'reservation_id' => $p->reservation_id,
                    'invoice_id' => $p->invoice_id, 'invoice_number' => $p->invoice?->number,
                    'user' => $p->user?->name, 'note' => $p->note,
                ])->values(),
            'movements' => $s->movements()->with('user:id,name')->orderBy('created_at')->get()
                ->map(fn ($m) => ['id' => $m->id, 'amount' => (string) $m->amount, 'concept' => $m->concept, 'at' => $m->created_at->toIso8601String(), 'user' => $m->user?->name])->values(),
        ];
    }
}
