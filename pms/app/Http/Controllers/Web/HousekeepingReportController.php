<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Housekeeping\DailyReport;
use App\Modules\Housekeeping\Models\HousekeepingNote;
use App\Modules\Housekeeping\Models\HousekeepingTask;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\PropertyAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Parte diario de gobernanta (imprimible) con tareas por unidad. */
class HousekeepingReportController extends Controller
{
    public function __construct(private PropertyAccess $access) {}

    public function show(Request $request, DailyReport $report): Response
    {
        $today = now()->toDateString();
        $date = $request->date('fecha')?->toDateString() ?? $today;

        return Inertia::render('HousekeepingReport', [
            'today' => $today,
            'date' => $date,
            'rows' => $report->rows($this->access->scopeIds($request), $date),
            'tasks' => collect(HousekeepingTask::TASKS)->map(fn ($label) => __($label)),
        ]);
    }

    /** Marca o desmarca una tarea hecha (quién y cuándo). No se pueden marcar días futuros. */
    public function task(Request $request, Unit $unit): RedirectResponse
    {
        $this->access->assert($request->user(), $unit->property_id);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now()->toDateString()],
            'task' => ['required', Rule::in(array_keys(HousekeepingTask::TASKS))],
            'done' => ['required', 'boolean'],
        ], ['date.before_or_equal' => __('No se pueden marcar tareas de días que aún no han llegado.')]);

        $match = ['unit_id' => $unit->id, 'date' => $data['date'], 'task' => $data['task']];
        if ($data['done']) {
            HousekeepingTask::firstOrCreate($match, [
                'property_id' => $unit->property_id,
                'user_id' => $request->user()->id,
                'user_name' => $request->user()->name,
            ]);
        } else {
            HousekeepingTask::where($match)->delete();
        }

        return back();
    }

    /** Hora prevista y observaciones de la unidad ese día. */
    public function note(Request $request, Unit $unit): RedirectResponse
    {
        $this->access->assert($request->user(), $unit->property_id);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'planned_time' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $match = ['unit_id' => $unit->id, 'date' => $data['date']];
        if (blank($data['planned_time'] ?? null) && blank($data['note'] ?? null)) {
            HousekeepingNote::where($match)->delete();
        } else {
            HousekeepingNote::updateOrCreate($match, [
                'property_id' => $unit->property_id,
                'planned_time' => $data['planned_time'] ?? null,
                'note' => $data['note'] ?? null,
                'user_name' => $request->user()->name,
            ]);
        }

        return back();
    }
}
