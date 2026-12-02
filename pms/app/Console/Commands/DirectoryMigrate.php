<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class DirectoryMigrate extends Command
{
    protected $signature = 'directory:migrate {--fresh : Borra y recrea el directorio}';

    protected $description = 'Ejecuta las migraciones de la base de datos del directorio';

    public function handle(): int
    {
        $database = config('cells.directory_connection');
        if (config("database.connections.{$database}.driver") === 'sqlite') {
            $path = config("database.connections.{$database}.database");
            if ($path !== ':memory:' && ! file_exists($path)) {
                touch($path);
            }
        }

        return $this->call($this->option('fresh') ? 'migrate:fresh' : 'migrate', [
            '--database' => $database,
            '--path' => 'database/migrations-directory',
            '--force' => true,
        ]);
    }
}
