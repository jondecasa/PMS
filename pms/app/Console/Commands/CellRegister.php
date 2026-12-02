<?php

namespace App\Console\Commands;

use App\Directory\Models\Cell;
use Illuminate\Console\Command;

class CellRegister extends Command
{
    protected $signature = 'cell:register
        {id : Identificador, p. ej. cell-eu-1}
        {url : URL base de la celda}
        {--region=eu-west}
        {--capacity= : Clientes máximos (por defecto cells.default_capacity)}
        {--dedicated : Celda exclusiva para un cliente grande}';

    protected $description = 'Registra (o actualiza) una celda en el directorio';

    public function handle(): int
    {
        $cell = Cell::updateOrCreate(['id' => $this->argument('id')], [
            'name' => $this->argument('id'),
            'region' => $this->option('region'),
            'base_url' => rtrim($this->argument('url'), '/'),
            'status' => Cell::OPEN,
            'capacity' => (int) ($this->option('capacity') ?: config('cells.default_capacity')),
            'dedicated' => (bool) $this->option('dedicated'),
        ]);

        $this->info("Celda {$cell->id} registrada ({$cell->region}, capacidad {$cell->capacity}).");

        return self::SUCCESS;
    }
}
