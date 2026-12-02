<?php

use App\Http\Controllers\Web\CentralLoginController;
use App\Http\Controllers\Web\FrontDeskController;
use App\Http\Controllers\Web\GuestCheckinController;
use App\Http\Controllers\Web\InvoiceController;
use App\Http\Controllers\Web\SettingsController;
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
    // Check-in online del huésped: público, con enlace secreto y límite de peticiones.
    Route::middleware('throttle:30,1')->group(function () {
        Route::get('checkin/{token}', [GuestCheckinController::class, 'show'])->name('guest.checkin');
        Route::post('checkin/{token}', [GuestCheckinController::class, 'store']);
    });

    Route::get('login', [SessionController::class, 'create'])->name('login');
    Route::post('login', [SessionController::class, 'store'])->middleware('throttle:10,1');

    Route::middleware(['auth', 'tenant.user', 'property.access'])->group(function () {
        Route::post('logout', [SessionController::class, 'destroy'])->name('logout');

        Route::redirect('/', '/hoy');
        Route::get('hoy', [FrontDeskController::class, 'today'])->name('today');
        Route::get('planning', [FrontDeskController::class, 'planning'])->name('planning');
        Route::post('alojamiento', [FrontDeskController::class, 'selectProperty'])->name('property.select');

        // Facturación (Verifactu).
        Route::get('facturas', [InvoiceController::class, 'index'])->name('invoices');
        Route::get('facturas/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::post('reservas/{reservation}/facturar', [InvoiceController::class, 'storeForReservation'])->name('reservations.invoice');
        Route::post('facturas/{invoice}/rectificar', [InvoiceController::class, 'rectify'])->name('invoices.rectify');
        Route::post('facturas/{invoice}/anular', [InvoiceController::class, 'void'])->name('invoices.void');

        // Configuración del cliente: solo administradores (propietario con acceso a todo).
        Route::middleware('can:admin')->prefix('configuracion')->group(function () {
            Route::get('/', [SettingsController::class, 'index'])->name('settings');
            Route::post('sociedades', [SettingsController::class, 'storeEntity']);
            Route::put('sociedades/{entity}', [SettingsController::class, 'updateEntity']);
            Route::post('alojamientos', [SettingsController::class, 'storeProperty']);
            Route::put('alojamientos/{property}', [SettingsController::class, 'updateProperty']);
            Route::post('alojamientos/{property}/tipologias', [SettingsController::class, 'storeUnitType']);
            Route::post('equipo', [SettingsController::class, 'storeUser']);
            Route::put('equipo/{user}', [SettingsController::class, 'updateUser']);
        });

        Route::post('reservas', [FrontDeskController::class, 'store'])->name('reservations.store');
        Route::get('reservas/{reservation}', [FrontDeskController::class, 'show'])->name('reservations.show');
        Route::patch('reservas/{reservation}/mover', [FrontDeskController::class, 'move'])->name('reservations.move');
        Route::post('reservas/{reservation}/checkin', [FrontDeskController::class, 'checkIn'])->name('reservations.checkin');
        Route::post('reservas/{reservation}/checkout', [FrontDeskController::class, 'checkOut'])->name('reservations.checkout');
        Route::post('reservas/{reservation}/cobro', [FrontDeskController::class, 'pay'])->name('reservations.pay');
        Route::post('reservas/{reservation}/cancelar', [FrontDeskController::class, 'cancel'])->name('reservations.cancel');
        Route::post('reservas/{reservation}/cargos', [FrontDeskController::class, 'addCharge'])->name('reservations.charges.store');
        Route::post('cargos/{charge}/anular', [FrontDeskController::class, 'voidCharge'])->name('charges.void');
        Route::get('reservas/{reservation}/huespedes', [FrontDeskController::class, 'guests'])->name('reservations.guests');
        Route::post('reservas/{reservation}/enlace-checkin', [FrontDeskController::class, 'checkinLink'])->name('reservations.checkin-link');

        Route::patch('unidades/{unit}/limpieza', [FrontDeskController::class, 'housekeeping'])->name('units.housekeeping');
    });
});
