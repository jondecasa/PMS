<?php

namespace App\Directory\Services;

use App\Directory\Models\Cell;
use RuntimeException;

/**
 * Decide en qué celda se crea un cliente nuevo: la celda abierta con más
 * hueco libre. Las celdas dedicadas solo reciben clientes de forma explícita.
 */
class CellPlacement
{
    public function choose(?string $preferredRegion = null): Cell
    {
        $cells = Cell::query()
            ->where('status', Cell::OPEN)
            ->where('dedicated', false)
            ->withCount('tenants')
            ->get()
            ->filter(fn (Cell $c) => $c->tenants_count < $c->capacity);

        if ($preferredRegion) {
            $inRegion = $cells->where('region', $preferredRegion);
            $cells = $inRegion->isNotEmpty() ? $inRegion : $cells;
        }

        $cell = $cells->sortByDesc(fn (Cell $c) => $c->capacity - $c->tenants_count)->first();

        if (! $cell) {
            throw new RuntimeException('No hay ninguna celda abierta con capacidad. Registra una celda nueva.');
        }

        // Si con este cliente se llena, deja de aceptar nuevos.
        if ($cell->tenants_count + 1 >= $cell->capacity) {
            $cell->forceFill(['status' => Cell::FULL])->save();
        }

        return $cell;
    }
}
