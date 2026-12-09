<?php

use App\Directory\Services\CellRouter;
use Illuminate\Support\Facades\Route;

/*
| Directorio: a qué celda ir para un cliente. Lo usa el login central
| (el usuario escribe su alojamiento y se le redirige a su celda).
*/
Route::get('resolve/{slug}', function (string $slug, CellRouter $router) {
    $route = $router->resolve(strtolower($slug));

    return $route && $route['status'] === 'active'
        ? response()->json(['slug' => $route['slug'], 'cell_url' => $route['base_url']])
        : response()->json(['message' => 'Cliente no encontrado.'], 404);
})->middleware('throttle:30,1');

// Webhook de Stripe (cobro de suscripciones). Sin CSRF (grupo api); lo protege la firma.
Route::post('webhooks/stripe', \App\Http\Controllers\Directory\StripeWebhookController::class);

// Webhook de Stripe Connect (cobros a huéspedes en las cuentas de los clientes).
Route::post('webhooks/stripe-connect', \App\Http\Controllers\Directory\StripeConnectWebhookController::class);

// Webhook de Channex (reservas de las OTAs). Lo protege la cabecera X-Channex-Secret.
Route::post('webhooks/channex', \App\Http\Controllers\Directory\ChannexWebhookController::class)->middleware('throttle:120,1');

// Webhook de WhatsApp (Meta): estados de entrega y respuestas de los huéspedes. Lo protege la firma.
Route::get('webhooks/whatsapp', [\App\Http\Controllers\Directory\WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1');
Route::post('webhooks/whatsapp', \App\Http\Controllers\Directory\WhatsAppWebhookController::class)->middleware('throttle:600,1');
