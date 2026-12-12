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

/*
| Limpieza: cada hora se mira qué alojamientos con la revisión nocturna
| activada tienen ya las 4:00 en su zona horaria, y se pasan a «Por revisar»
| sus habitaciones ocupadas. Una vez al día por alojamiento.
*/
Schedule::command('housekeeping:stayovers')->hourlyAt(1)->onOneServer()->withoutOverlapping();

/*
| Channex: cada minuto se envían los cambios de disponibilidad y precios
| apuntados y se recogen las reservas nuevas (además del webhook, por si se
| pierde alguno).
*/
Schedule::command('channex:sync')->everyMinute()->onOneServer()->withoutOverlapping();

/*
| Verifactu: registros que siguen pendientes de enviar a la AEAT (control de
| flujo entre envíos, cortes de conexión o trabajos de cola perdidos).
*/
Schedule::command('verifactu:send')->everyMinute()->onOneServer()->withoutOverlapping();

/*
| Emails al huésped: cada hora se envían los recordatorios, instrucciones de
| llegada y peticiones de reseña que tocan (cada alojamiento a partir de su
| hora, en su zona horaria). La confirmación sale al crear la reserva.
*/
Schedule::command('guest-emails:send')->hourlyAt(5)->onOneServer()->withoutOverlapping();
Schedule::command('mail:fetch')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

/*
| Motor de reservas: cada minuto se cancelan las reservas web que no se
| pagaron en su plazo (30 minutos) y se liberan sus unidades.
*/
Schedule::command('booking:expire')->everyMinute()->onOneServer()->withoutOverlapping();

/*
| Parte de viajeros: cada hora se vuelven a consultar en SES.Hospedajes los
| partes enviados que siguen sin respuesta del Ministerio.
*/
Schedule::command('ses:check')->hourlyAt(20)->onOneServer()->withoutOverlapping();

/*
| Registro de actividad: se conserva un año.
*/
/*
| Club de fidelización: cada noche cada cliente queda en su nivel (las
| estancias que salen del periodo del club dejan de contar).
*/
Schedule::command('loyalty:recalc')->dailyAt('04:20')->onOneServer()->withoutOverlapping();

Schedule::command('activity:prune')->dailyAt('03:40')->onOneServer()->withoutOverlapping();
