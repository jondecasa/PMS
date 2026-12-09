<?php

namespace App\Modules\Housekeeping;

use App\Modules\Housekeeping\Models\HousekeepingNote;
use App\Modules\Housekeeping\Models\HousekeepingTask;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * Parte diario de gobernanta: por unidad, su situación ese día (ocupada,
 * reservada, bloqueada o libre, y su limpieza), personas, entradas y
 * salidas, hora prevista, observaciones y las tareas hechas (quién y cuándo).
 *
 * Grifos: si la unidad lleva los días configurados en su alojamiento sin
 * alquilarse (ni abrir los grifos), la tarea queda pendiente.
 */
class DailyReport
{
    private const LIVE = [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT];

    /**
     * @param  string[]  $propertyIds
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $propertyIds, string $date): array
    {
        $units = Unit::with('property:id,name,faucets_idle_days', 'unitType:id,name')->whereIn('property_id', $propertyIds)
            ->orderBy('property_id')->orderBy('sort')->get();
        $ids = $units->pluck('id');

        $res = Reservation::whereIn('unit_id', $ids)->whereIn('status', self::LIVE)
            ->where('arrival', '<=', $date)->where('departure', '>=', $date)
            ->get(['unit_id', 'arrival', 'departure', 'status', 'adults', 'children', 'eta']);

        // Última noche ocupada antes de este día y último día con los grifos abiertos.
        $lastStay = Reservation::whereIn('unit_id', $ids)->whereIn('status', self::LIVE)->where('arrival', '<', $date)
            ->groupBy('unit_id')->selectRaw('unit_id, max(departure) as last')->pluck('last', 'unit_id');
        $lastFaucets = HousekeepingTask::whereIn('unit_id', $ids)->where('task', 'faucets')->where('date', '<', $date)
            ->groupBy('unit_id')->selectRaw('unit_id, max(date) as last')->pluck('last', 'unit_id');

        $tasks = HousekeepingTask::whereIn('unit_id', $ids)->where('date', $date)->get()->groupBy('unit_id');
        $notes = HousekeepingNote::whereIn('unit_id', $ids)->where('date', $date)->get()->keyBy('unit_id');
        $day = CarbonImmutable::parse($date);

        return $units->map(function (Unit $u) use ($res, $date, $day, $lastStay, $lastFaucets, $tasks, $notes) {
            $mine = $res->where('unit_id', $u->id);
            $staying = $mine->first(fn ($r) => $r->arrival->toDateString() <= $date && $r->departure->toDateString() > $date);
            $arriving = $staying && $staying->arrival->toDateString() === $date ? $staying : null;
            $leaving = $mine->first(fn ($r) => $r->departure->toDateString() === $date);

            $state = match (true) {
                $u->maintenance => 'blocked',
                $staying && ! $arriving => 'occupied',
                (bool) $arriving => 'reserved',
                default => 'free',
            };

            // Días sin alquilar: desde la última salida (o desde que se abrieron los grifos, o se dio de alta la unidad).
            $refs = array_filter([
                $lastStay->get($u->id) ? min(substr((string) $lastStay->get($u->id), 0, 10), $date) : null,
                $lastFaucets->get($u->id) ? substr((string) $lastFaucets->get($u->id), 0, 10) : null,
                $u->created_at?->toDateString(),
            ]);
            $ref = $refs ? max($refs) : $date;
            $idle = $staying && ! $arriving ? 0 : (int) CarbonImmutable::parse($ref)->diffInDays($day);
            $limit = (int) ($u->property->faucets_idle_days ?? 7);

            $done = ($tasks->get($u->id) ?? collect())->mapWithKeys(fn (HousekeepingTask $t) => [
                $t->task => ['user' => $t->user_name, 'at' => $t->created_at->toIso8601String()],
            ]);
            $note = $notes->get($u->id);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'type' => $u->unitType->name,
                'property' => $u->property->name,
                'state' => $state,
                'housekeeping_status' => $u->housekeeping_status,
                'maintenance_reason' => $u->maintenance ? $u->maintenance_reason : null,
                'pax' => $staying ? $staying->adults + $staying->children : null,
                'arrival' => $arriving ? ['pax' => $arriving->adults + $arriving->children, 'eta' => $arriving->eta] : null,
                'departure' => $leaving ? ['pax' => $leaving->adults + $leaving->children] : null,
                'idle_days' => $idle,
                'faucets_due' => $limit > 0 && $idle >= $limit,
                'planned_time' => $note?->planned_time,
                'note' => $note?->note,
                'tasks' => (object) $done->all(),
            ];
        })->values()->all();
    }
}
