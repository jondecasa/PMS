<?php

use App\Http\Controllers\Internal\TenantController;
use Illuminate\Support\Facades\Route;

// API interna entre el directorio y las celdas. Protegida con token compartido.
Route::post('tenants', [TenantController::class, 'store']);
Route::put('tenants/{id}/status', [TenantController::class, 'status'])->whereUuid('id');
