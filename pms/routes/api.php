<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PlanningController;
use App\Http\Controllers\Api\ReservationController;
use Illuminate\Support\Facades\Route;

/*
| Toda la API de la celda va bajo el middleware 'tenant': sin cliente
| identificado no se llega a ningún controlador.
*/
Route::middleware('tenant')->group(function () {
    Route::post('auth/token', [AuthController::class, 'token'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'tenant.user', 'property.access'])->group(function () {
        Route::get('me', fn () => request()->user()->only('id', 'name', 'email', 'role'));
        Route::get('planning', PlanningController::class);
        Route::post('reservations', [ReservationController::class, 'store']);
        Route::get('reservations/{reservation}', [ReservationController::class, 'show']);
        Route::patch('reservations/{reservation}/move', [ReservationController::class, 'move']);
    });
});
