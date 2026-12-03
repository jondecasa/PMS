<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Suscripción: el día 1 de cada mes se mide el uso del mes que termina y se
| cobra. Ambos comandos son idempotentes (repetirlos no duplica nada).
| Requiere el planificador en producción: * * * * * php artisan schedule:run
*/
Schedule::command('billing:snapshot', ['--period' => now()->subMonthNoOverflow()->format('Y-m')])
    ->monthlyOn(1, '02:00')->timezone('Europe/Madrid')->onOneServer()->withoutOverlapping();

Schedule::command('billing:charge', ['--period' => now()->subMonthNoOverflow()->format('Y-m')])
    ->monthlyOn(1, '03:00')->timezone('Europe/Madrid')->onOneServer()->withoutOverlapping();

// Reintento de cobros fallidos y pendientes, una semana después.
Schedule::command('billing:charge', ['--period' => now()->subMonthNoOverflow()->format('Y-m')])
    ->monthlyOn(8, '03:00')->timezone('Europe/Madrid')->onOneServer()->withoutOverlapping();
