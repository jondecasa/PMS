<?php

use App\Http\Controllers\Web\CentralLoginController;
use App\Http\Controllers\Web\FrontDeskController;
use App\Http\Controllers\Web\SessionController;
use Illuminate\Support\Facades\Route;

/*
| Dominio central (p. ej. pms.example): elegir alojamiento y saltar a su subdominio.
*/
Route::domain(config('cells.central_domain'))->group(function () {
    Route::get('/', [CentralLoginController::class, 'show'])->name('central');
    Route::post('/', [CentralLoginController::class, 'go'])->middleware('throttle:20,1');
});

/*
| Subdominio de cada cliente ({slug}.pms.example): recepción.
*/
Route::middleware('tenant')->group(function () {
    Route::get('login', [SessionController::class, 'create'])->name('login');
    Route::post('login', [SessionController::class, 'store'])->middleware('throttle:10,1');

    Route::middleware(['auth', 'tenant.user'])->group(function () {
        Route::post('logout', [SessionController::class, 'destroy'])->name('logout');

        Route::redirect('/', '/hoy');
        Route::get('hoy', [FrontDeskController::class, 'today'])->name('today');
        Route::get('planning', [FrontDeskController::class, 'planning'])->name('planning');

        Route::post('reservas', [FrontDeskController::class, 'store'])->name('reservations.store');
        Route::get('reservas/{reservation}', [FrontDeskController::class, 'show'])->name('reservations.show');
        Route::patch('reservas/{reservation}/mover', [FrontDeskController::class, 'move'])->name('reservations.move');
        Route::post('reservas/{reservation}/checkin', [FrontDeskController::class, 'checkIn'])->name('reservations.checkin');
        Route::post('reservas/{reservation}/checkout', [FrontDeskController::class, 'checkOut'])->name('reservations.checkout');
        Route::post('reservas/{reservation}/cobro', [FrontDeskController::class, 'pay'])->name('reservations.pay');
        Route::post('reservas/{reservation}/cancelar', [FrontDeskController::class, 'cancel'])->name('reservations.cancel');

        Route::patch('unidades/{unit}/limpieza', [FrontDeskController::class, 'housekeeping'])->name('units.housekeeping');
    });
});
