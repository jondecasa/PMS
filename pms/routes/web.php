<?php

use App\Http\Controllers\Web\CentralLoginController;
use App\Http\Controllers\Web\FrontDeskController;
use App\Http\Controllers\Web\GuestCheckinController;
use App\Http\Controllers\Web\HousekeepingReportController;
use App\Http\Controllers\Web\InvoiceController;
use App\Http\Controllers\Web\SettingsController;
use App\Http\Controllers\Web\SessionController;
use App\Http\Controllers\Web\WhatsAppController;
use App\Modules\WhatsApp\WhatsApp;
use App\Modules\Access\Roles;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Dominio central (p. ej. pms.example): elegir alojamiento y saltar a su subdominio.
*/
Route::domain(config('cells.central_domain'))->group(function () {
    // Portada de ventas y petición de demo.
    Route::get('/', [\App\Http\Controllers\Web\LandingController::class, 'show'])->name('landing');
    Route::post('demo', [\App\Http\Controllers\Web\LandingController::class, 'demo'])->middleware('throttle:5,1');
    // Entrada común: elegir alojamiento y saltar a su subdominio.
    Route::get('entrar', [CentralLoginController::class, 'show'])->name('central');
    Route::post('entrar', [CentralLoginController::class, 'go'])->middleware('throttle:20,1');
    // Aviso legal y política de privacidad.
    Route::get('aviso-legal', [\App\Http\Controllers\Web\LegalController::class, 'notice'])->name('legal.notice');
    Route::get('privacidad', [\App\Http\Controllers\Web\LegalController::class, 'privacy'])->name('legal.privacy');
    // Los precios están en la portada; la antigua página lleva a su sección.
    Route::get('precios', fn () => redirect('/#precios', 301))->name('pricing');
});

/*
| Subdominio de cada cliente ({slug}.pms.example): recepción.
*/
Route::middleware('tenant')->group(function () {
    // Check-in online del huésped: público, con enlace secreto y límite de peticiones.
    Route::middleware('throttle:30,1')->group(function () {
        Route::get('checkin/{token}', [GuestCheckinController::class, 'show'])->name('guest.checkin');
        Route::post('checkin/{token}', [GuestCheckinController::class, 'store']);
        Route::post('checkin/{token}/pagar', [GuestCheckinController::class, 'pay'])->middleware('throttle:10,1');
        // Encuesta de satisfacción del huésped.
        Route::get('encuesta/{token}', [\App\Http\Controllers\Web\GuestSurveyController::class, 'show']);
        Route::post('encuesta/{token}', [\App\Http\Controllers\Web\GuestSurveyController::class, 'store'])->middleware('throttle:10,1');
    });

    // Pago con tarjeta del huésped: público, con enlace secreto.
    Route::middleware('throttle:60,1')->prefix('pago/{token}')->group(function () {
        Route::get('/', [\App\Http\Controllers\Web\PublicPaymentController::class, 'show']);
        Route::post('iniciar', [\App\Http\Controllers\Web\PublicPaymentController::class, 'start']);
        Route::post('reintentar', [\App\Http\Controllers\Web\PublicPaymentController::class, 'retry'])->middleware('throttle:10,1');
        Route::get('ok', [\App\Http\Controllers\Web\PublicPaymentController::class, 'back']);
        Route::get('ko', [\App\Http\Controllers\Web\PublicPaymentController::class, 'back']);
        Route::post('notificacion', [\App\Http\Controllers\Web\PublicPaymentController::class, 'notify']); // Redsys, servidor a servidor
        Route::match(['get', 'post'], 'simulado', [\App\Http\Controllers\Web\PublicPaymentController::class, 'simulated']);
    });

    // Motor de reservas de la web del alojamiento: público, sin login.
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('booking', [\App\Http\Controllers\Web\BookingEngineController::class, 'index']);
        Route::get('booking-{slug}', [\App\Http\Controllers\Web\BookingEngineController::class, 'show'])->where('slug', '[a-z0-9-]+');
        Route::post('booking-{slug}', [\App\Http\Controllers\Web\BookingEngineController::class, 'store'])->where('slug', '[a-z0-9-]+')->middleware('throttle:10,1');
    });

    // Logo y portada de la página de reservas.
    Route::get('booking-media/{property}/{file}', [\App\Http\Controllers\Web\BookingEngineController::class, 'media'])
        ->where('file', '(logo|hero)-[a-z0-9]{12}\.webp')->middleware('throttle:600,1');

    // Fotos de los productos (venta cruzada en el motor de reservas).
    Route::get('producto-foto/{product}/{file}', [\App\Http\Controllers\Web\ProductsController::class, 'photo'])
        ->where('file', 'product-[a-z0-9]{12}\.webp')->middleware('throttle:600,1');

    // Fotos de las unidades: públicas para el motor de reservas.
    Route::get('fotos/{photo}/{size?}', [\App\Http\Controllers\Web\UnitPhotoController::class, 'show'])
        ->where('size', 'mini')->middleware('throttle:600,1');

    Route::get('login', [SessionController::class, 'create'])->name('login');
    Route::post('login', [SessionController::class, 'store'])->middleware('throttle:10,1');
    // Segundo paso con el doble factor: el código de la app o uno de recuperación.
    Route::get('login/codigo', [SessionController::class, 'challenge'])->name('login.two-factor');
    Route::post('login/codigo', [SessionController::class, 'verify'])->middleware('throttle:10,1');

    Route::middleware(['auth', 'tenant.user', 'property.access', 'two.factor'])->group(function () {
        Route::post('logout', [SessionController::class, 'destroy'])->name('logout');
        Route::post('idioma', [SessionController::class, 'locale'])->name('locale');
        // Perfil propio: nombre, idioma, contraseña y doble factor.
        // Cuentas demo: cambiar de usuario para ver cada perfil (fuera de la demo, 404).
        Route::post('demo/usuario', [\App\Http\Controllers\Web\DemoController::class, 'switchUser'])->middleware('throttle:30,1');
        Route::get('perfil', [\App\Http\Controllers\Web\ProfileController::class, 'show'])->name('profile');
        Route::put('perfil', [\App\Http\Controllers\Web\ProfileController::class, 'update']);
        Route::put('perfil/contrasena', [\App\Http\Controllers\Web\ProfileController::class, 'password'])->middleware('throttle:6,1');
        Route::post('perfil/doble-factor', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorStart'])->middleware('throttle:6,1');
        Route::post('perfil/doble-factor/confirmar', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorConfirm'])->middleware('throttle:10,1');
        Route::post('perfil/doble-factor/codigos', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorCodes'])->middleware('throttle:6,1');
        Route::delete('perfil/doble-factor', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorDisable'])->middleware('throttle:6,1');

        // Inicio según el rol (recepción -> Hoy, limpieza -> tablero, contabilidad -> facturas).
        Route::get('/', fn () => redirect(Roles::home(request()->user()->role)))->name('home');
        Route::get('sin-acceso', fn () => Inertia::render('NoAccess'))->name('no-access');
        Route::post('alojamiento', [FrontDeskController::class, 'selectProperty'])->name('property.select');

        // Recepción: consultar.
        Route::middleware('can:frontdesk.view')->group(function () {
            Route::get('hoy', [FrontDeskController::class, 'today'])->name('today');
            Route::get('planning', [FrontDeskController::class, 'planning'])->name('planning');
            Route::get('reservas/{reservation}', [FrontDeskController::class, 'show'])->name('reservations.show');
            // Reservas de grupo: lista, ficha y rooming list en CSV.
            Route::get('grupos', [\App\Http\Controllers\Web\GroupsController::class, 'index'])->name('groups');
            Route::get('grupos/{group}', [\App\Http\Controllers\Web\GroupsController::class, 'show'])->whereUuid('group');
            Route::get('grupos/{group}/rooming.csv', [\App\Http\Controllers\Web\GroupsController::class, 'csv'])->whereUuid('group');
            // Fichas de cliente: lista, buscador del alta de reservas y ficha con historial.
            Route::get('clientes', [\App\Http\Controllers\Web\CustomersController::class, 'index'])->name('customers');
            Route::get('clientes/buscar', [\App\Http\Controllers\Web\CustomersController::class, 'lookup'])->middleware('throttle:120,1');
            Route::get('clientes/{customer}', [\App\Http\Controllers\Web\CustomersController::class, 'show'])->whereUuid('customer');
            // Mensajes con los huéspedes (WhatsApp, OTA y email).
            Route::get('mensajes', [\App\Http\Controllers\Web\MessagesController::class, 'index'])->name('messages');
        });

        // Recepción: operar reservas.
        Route::middleware('can:reservations.manage')->group(function () {
            Route::post('reservas', [FrontDeskController::class, 'store'])->name('reservations.store');
            Route::get('presupuesto', [\App\Http\Controllers\Web\RatesController::class, 'quote'])->middleware('throttle:120,1');
            Route::get('unidades-libres', \App\Http\Controllers\Web\AvailabilityController::class)->middleware('throttle:120,1');
            Route::patch('reservas/{reservation}/mover', [FrontDeskController::class, 'move'])->name('reservations.move');
            Route::post('reservas/{reservation}/checkin', [FrontDeskController::class, 'checkIn'])->name('reservations.checkin');
            Route::post('reservas/{reservation}/checkout', [FrontDeskController::class, 'checkOut'])->name('reservations.checkout');
            Route::post('reservas/{reservation}/cancelar', [FrontDeskController::class, 'cancel'])->name('reservations.cancel');
            Route::get('reservas/{reservation}/huespedes', [FrontDeskController::class, 'guests'])->name('reservations.guests');
            Route::post('reservas/{reservation}/enlace-checkin', [FrontDeskController::class, 'checkinLink'])->name('reservations.checkin-link');
            Route::post('reservas/{reservation}/parte-ses', [FrontDeskController::class, 'resendTravellerReport'])->name('reservations.ses');
            Route::post('reservas/{reservation}/ses-reserva/{communication}', [FrontDeskController::class, 'retrySesBooking'])->name('reservations.ses-booking');
            Route::post('reservas/{reservation}/emails', [\App\Http\Controllers\Web\GuestEmailsController::class, 'send'])->middleware('throttle:20,1');
            Route::post('reservas/{reservation}/whatsapp', [WhatsAppController::class, 'send'])->middleware('throttle:20,1');
            Route::post('mensajes/{reservation}', [\App\Http\Controllers\Web\MessagesController::class, 'send'])->middleware('throttle:30,1');
            Route::post('mensajes/{reservation}/no-leido', [\App\Http\Controllers\Web\MessagesController::class, 'unread']);
            Route::post('reservas/{reservation}/whatsapp/respuesta', [WhatsAppController::class, 'reply'])->middleware('throttle:30,1');
            Route::get('reservas/{reservation}/whatsapp/enlace', [WhatsAppController::class, 'link'])->middleware('throttle:30,1');
            Route::patch('reservas/{reservation}/idioma', [\App\Http\Controllers\Web\GuestEmailsController::class, 'locale']);
            Route::get('grupos/disponibles', [\App\Http\Controllers\Web\GroupsController::class, 'available'])->middleware('throttle:120,1');
            Route::post('grupos', [\App\Http\Controllers\Web\GroupsController::class, 'store']);
            Route::put('grupos/{group}/rooming', [\App\Http\Controllers\Web\GroupsController::class, 'rooming']);
            Route::post('grupos/{group}/habitaciones', [\App\Http\Controllers\Web\GroupsController::class, 'addRoom']);
            Route::post('grupos/{group}/cancelar', [\App\Http\Controllers\Web\GroupsController::class, 'cancel']);
            Route::put('clientes/{customer}', [\App\Http\Controllers\Web\CustomersController::class, 'update']);
            Route::post('clientes/{customer}/fusionar', [\App\Http\Controllers\Web\CustomersController::class, 'merge']);
            Route::put('clientes/{customer}/club', [\App\Http\Controllers\Web\CustomersController::class, 'club']);
        });

        // Calendario de precios: precio por noche de cada tipología y fecha. Está dentro de
        // Configuración, pero con su propio permiso (recepción puede cambiar precios).
        Route::middleware('can:rates.manage')->group(function () {
            // Precios (ARI): temporadas pintadas, tarifas por canal, costes y calendario día a día.
            Route::controller(\App\Http\Controllers\Web\PricesController::class)->prefix('configuracion/precios')->group(function () {
                Route::get('/', 'seasons')->name('prices');
                Route::post('temporadas', 'storeSeason');
                Route::put('temporadas/{season}', 'updateSeason');
                Route::delete('temporadas/{season}', 'destroySeason');
                Route::post('pintar', 'paint');
                Route::get('tarifas', 'tariffs');
                Route::put('tarifas', 'saveTariff');
                Route::get('costes', 'costs');
                Route::post('costes', 'storeCost');
                Route::put('costes/{cost}', 'updateCost');
                Route::delete('costes/{cost}', 'destroyCost');
                Route::get('comparador', 'compare');
                Route::get('restricciones', 'restrictions');
                Route::post('restricciones', 'storeRestriction');
                Route::post('restricciones/quitar', 'clearRestrictions');
                Route::put('restricciones/{restriction}', 'updateRestriction');
                Route::delete('restricciones/{restriction}', 'destroyRestriction');
            });
            Route::get('configuracion/precios/calendario', [\App\Http\Controllers\Web\RatesCalendarController::class, 'index'])->name('rates');
            Route::post('configuracion/precios', [\App\Http\Controllers\Web\RatesCalendarController::class, 'update'])->name('rates.update');
            // Dirección antigua: los enlaces guardados siguen funcionando.
            Route::get('tarifas', fn (\Illuminate\Http\Request $request) => redirect()->to('/configuracion/precios/calendario'.($request->getQueryString() ? '?'.$request->getQueryString() : '')));
        });

        // Cobros con tarjeta (enlace de pago, fianzas).
        Route::middleware('can:folio.manage')->group(function () {
            Route::post('reservas/{reservation}/cobros-tarjeta', [\App\Http\Controllers\Web\GuestPaymentController::class, 'store']);
            Route::post('cobros-tarjeta/{payment}/capturar', [\App\Http\Controllers\Web\GuestPaymentController::class, 'capture']);
            Route::post('cobros-tarjeta/{payment}/liberar', [\App\Http\Controllers\Web\GuestPaymentController::class, 'release']);
        });
        Route::post('cobros-tarjeta/{payment}/devolver', [\App\Http\Controllers\Web\GuestPaymentController::class, 'refund'])->middleware('can:payments.refund');

        // Ficha: cargos y cobros.
        Route::middleware('can:folio.manage')->group(function () {
            Route::post('reservas/{reservation}/cobro', [FrontDeskController::class, 'pay'])->name('reservations.pay');
            Route::post('reservas/{reservation}/cargos', [FrontDeskController::class, 'addCharge'])->name('reservations.charges.store');
            Route::post('grupos/{group}/cobro', [\App\Http\Controllers\Web\GroupsController::class, 'pay']);
            Route::post('reservas/{reservation}/productos', [FrontDeskController::class, 'addProduct'])->name('reservations.products.store');
            Route::post('cargos/{charge}/anular', [FrontDeskController::class, 'voidCharge'])->name('charges.void');
            Route::post('reservas/{reservation}/tasa-turistica', [\App\Http\Controllers\Web\TouristTaxController::class, 'recalc']);
            // Caja por turno y usuario: apertura, entradas y salidas, cierre con recuento.
            Route::get('caja', [\App\Http\Controllers\Web\CashController::class, 'index'])->name('cash');
            Route::post('caja/abrir', [\App\Http\Controllers\Web\CashController::class, 'open']);
            Route::post('caja/{shift}/movimientos', [\App\Http\Controllers\Web\CashController::class, 'movement'])->whereUuid('shift');
            Route::post('caja/{shift}/cerrar', [\App\Http\Controllers\Web\CashController::class, 'close'])->whereUuid('shift');
        });
        Route::put('caja/ajustes/{property}', [\App\Http\Controllers\Web\CashController::class, 'settings'])->middleware('can:settings')->whereUuid('property');

        // Limpieza.
        Route::middleware('can:housekeeping')->group(function () {
            Route::get('limpieza', [FrontDeskController::class, 'housekeepingBoard'])->name('housekeeping');
            Route::patch('unidades/{unit}/limpieza', [FrontDeskController::class, 'housekeeping'])->name('units.housekeeping');
            // Parte diario de gobernanta.
            Route::get('limpieza/parte', [HousekeepingReportController::class, 'show'])->name('housekeeping.report');
            Route::put('limpieza/parte/{unit}/tarea', [HousekeepingReportController::class, 'task'])->name('housekeeping.task');
            Route::put('limpieza/parte/{unit}/nota', [HousekeepingReportController::class, 'note'])->name('housekeeping.note');
        });

        // Informes (y su exportación a CSV para Excel).
        Route::middleware('can:reports.view')->group(function () {
            Route::get('informes', [\App\Http\Controllers\Web\ReportsController::class, 'index'])->name('reports');
            Route::get('informes/{report}.csv', [\App\Http\Controllers\Web\ReportsController::class, 'export'])->middleware('throttle:30,1');
            Route::get('informes/ine/{property}.xml', [\App\Http\Controllers\Web\ReportsController::class, 'ineXml'])->middleware('throttle:30,1')->whereUuid('property');
            Route::put('informes/ine/{property}', [\App\Http\Controllers\Web\ReportsController::class, 'ineSettings'])->middleware('can:settings')->whereUuid('property');
        });

        // Facturación (Verifactu).
        Route::get('facturas', [InvoiceController::class, 'index'])->middleware('can:invoices.view')->name('invoices');
        Route::get('facturas/{invoice}', [InvoiceController::class, 'show'])->middleware('can:invoices.view')->name('invoices.show');
        Route::post('reservas/{reservation}/facturar', [InvoiceController::class, 'storeForReservation'])->middleware('can:invoices.issue')->name('reservations.invoice');
        Route::post('grupos/{group}/facturar', [\App\Http\Controllers\Web\GroupsController::class, 'invoice'])->middleware('can:invoices.issue');
        Route::post('facturas/{invoice}/rectificar', [InvoiceController::class, 'rectify'])->middleware('can:invoices.correct')->name('invoices.rectify');
        Route::post('facturas/{invoice}/anular', [InvoiceController::class, 'void'])->middleware('can:invoices.correct')->name('invoices.void');

        // Plataforma: clientes, cobros y tarifas de Kaku (solo en la cuenta que factura la suscripción).
        Route::middleware('can:platform')->prefix('plataforma')->group(function () {
            Route::get('/', [\App\Http\Controllers\Web\PlatformController::class, 'index'])->name('platform');
            Route::post('clientes', [\App\Http\Controllers\Web\PlatformController::class, 'store'])->middleware('throttle:10,1');
            Route::get('clientes/{client}', [\App\Http\Controllers\Web\PlatformController::class, 'show'])->whereUuid('client');
            Route::put('clientes/{client}/estado', [\App\Http\Controllers\Web\PlatformController::class, 'status'])->whereUuid('client');
            Route::put('clientes/{client}/tarifa', [\App\Http\Controllers\Web\PlatformController::class, 'plan'])->whereUuid('client');
            Route::put('clientes/{client}/css', [\App\Http\Controllers\Web\PlatformController::class, 'css'])->whereUuid('client');
            Route::post('clientes/{client}/alojamientos', [\App\Http\Controllers\Web\PlatformController::class, 'storeProperty'])->whereUuid('client')->middleware('throttle:20,1');
            Route::put('clientes/{client}/alojamientos/{property}/tarifa', [\App\Http\Controllers\Web\PlatformController::class, 'propertyPlan'])->whereUuid(['client', 'property']);
            Route::post('cobros/{charge}/reintentar', [\App\Http\Controllers\Web\PlatformController::class, 'retry'])->middleware('throttle:10,1');
            Route::get('tarifas', [\App\Http\Controllers\Web\PlatformController::class, 'priceLists']);
            Route::post('tarifas', [\App\Http\Controllers\Web\PlatformController::class, 'storePriceList']);
            Route::put('tarifas/{version}/vigente', [\App\Http\Controllers\Web\PlatformController::class, 'currentPriceList']);
            Route::delete('tarifas/{version}', [\App\Http\Controllers\Web\PlatformController::class, 'destroyPriceList']);
        });

        // Configuración del cliente: solo administradores (propietario con acceso a todo).
        Route::middleware('can:admin')->prefix('configuracion')->group(function () {
            Route::get('/', [SettingsController::class, 'index'])->name('settings');
            Route::post('demo/regenerar', [\App\Http\Controllers\Web\DemoController::class, 'regenerate'])->middleware('throttle:6,1');
            Route::post('sociedades', [SettingsController::class, 'storeEntity']);
            Route::put('sociedades/{entity}', [SettingsController::class, 'updateEntity']);
            // Sistema fiscal de la sociedad: Verifactu o TicketBAI (territorio y certificado de firma).
            Route::put('sociedades/{entity}/fiscal', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'update']);
            Route::post('sociedades/{entity}/certificado', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'storeCertificate'])->middleware('throttle:10,1');
            Route::post('sociedades/{entity}/certificado-pruebas', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'testCertificate'])->middleware('throttle:6,1');
            Route::delete('sociedades/{entity}/certificado', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'destroyCertificate']);
            // Credenciales del servicio web de SES.Hospedajes (parte de viajeros).
            Route::put('sociedades/{entity}/ses', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'updateSes']);
            Route::post('alojamientos', [SettingsController::class, 'storeProperty']);
            Route::put('alojamientos/{property}', [SettingsController::class, 'updateProperty']);
            Route::post('tipologias', [SettingsController::class, 'storeUnitType']);
            Route::put('tipologias/{unitType}', [SettingsController::class, 'updateUnitType']);
            Route::delete('tipologias/{unitType}', [SettingsController::class, 'destroyUnitType']);
            Route::post('alojamientos/{property}/unidades', [SettingsController::class, 'storeUnits']);
            Route::put('unidades/{unit}', [SettingsController::class, 'updateUnit']);
            Route::patch('unidades/{unit}/mantenimiento', [SettingsController::class, 'unitMaintenance']);
            Route::patch('unidades/{unit}/orden', [SettingsController::class, 'moveUnit']);
            Route::delete('unidades/{unit}', [SettingsController::class, 'destroyUnit']);
            Route::post('unidades/{unit}/fotos', [\App\Http\Controllers\Web\UnitPhotoController::class, 'store'])->middleware('throttle:30,1');
            Route::patch('fotos/{photo}/orden', [\App\Http\Controllers\Web\UnitPhotoController::class, 'move']);
            Route::delete('fotos/{photo}', [\App\Http\Controllers\Web\UnitPhotoController::class, 'destroy']);
            // Planes de tarifa y recargo de fin de semana de cada alojamiento.
            Route::put('tarifas/alojamiento/{property}', [\App\Http\Controllers\Web\RatesController::class, 'updateProperty']);
            Route::post('tarifas/planes', [\App\Http\Controllers\Web\RatesController::class, 'storePlan']);
            Route::put('tarifas/planes/{plan}', [\App\Http\Controllers\Web\RatesController::class, 'updatePlan']);
            Route::delete('tarifas/planes/{plan}', [\App\Http\Controllers\Web\RatesController::class, 'destroyPlan']);
            // Motor de reservas de la web de cada alojamiento.
            Route::put('motor-reservas/{property}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'update']);
            Route::put('motor-reservas/{property}/diseno', [\App\Http\Controllers\Web\BookingSettingsController::class, 'design']);
            Route::post('motor-reservas/{property}/imagen/{kind}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'image'])->whereIn('kind', ['logo', 'hero'])->middleware('throttle:30,1');
            Route::delete('motor-reservas/{property}/imagen/{kind}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'removeImage'])->whereIn('kind', ['logo', 'hero']);
            Route::post('motor-reservas/{property}/promociones', [\App\Http\Controllers\Web\BookingSettingsController::class, 'storePromo']);
            Route::put('motor-reservas/promociones/{promo}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'updatePromo']);
            Route::delete('motor-reservas/promociones/{promo}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'destroyPromo']);
            // Tasa turística de cada alojamiento (comunidad, importe y reglas).
            Route::put('tasa-turistica/{property}', [\App\Http\Controllers\Web\TouristTaxController::class, 'update']);
            // Catálogo de productos y extras de cada alojamiento.
            Route::post('productos/{property}', [\App\Http\Controllers\Web\ProductsController::class, 'store']);
            Route::put('productos/{product}', [\App\Http\Controllers\Web\ProductsController::class, 'update']);
            Route::patch('productos/{product}/orden', [\App\Http\Controllers\Web\ProductsController::class, 'move']);
            Route::delete('productos/{product}', [\App\Http\Controllers\Web\ProductsController::class, 'destroy']);
            Route::post('productos/{product}/foto', [\App\Http\Controllers\Web\ProductsController::class, 'image'])->middleware('throttle:30,1');
            Route::delete('productos/{product}/foto', [\App\Http\Controllers\Web\ProductsController::class, 'removeImage']);
            // Emails al huésped: cuándo se envía cada uno y con qué texto.
            Route::put('emails/{property}', [\App\Http\Controllers\Web\GuestEmailsController::class, 'updateProperty']);
            // Correo de cada alojamiento: cuenta (SMTP/IMAP), alertas y recibidos.
            Route::prefix('correo')->controller(\App\Http\Controllers\Web\MailController::class)->group(function () {
                Route::put('{property}', 'saveAccount')->middleware('throttle:20,1');
                Route::delete('{property}', 'deleteAccount');
                Route::post('{property}/probar-envio', 'testSmtp')->middleware('throttle:10,1');
                Route::post('{property}/probar-buzon', 'testImap')->middleware('throttle:10,1');
                Route::put('{property}/alertas/{kind}', 'saveAlert')->whereIn('kind', array_keys(\App\Modules\Mail\MailAlerts::KINDS));
                Route::put('mensajes/{message}/leido', 'markRead');
            });
            // Club de fidelización: el club, sus niveles y el recálculo.
            Route::prefix('club')->controller(\App\Http\Controllers\Web\LoyaltyController::class)->group(function () {
                Route::put('/', 'saveClub');
                Route::post('niveles', 'storeLevel');
                Route::put('niveles/{level}', 'updateLevel');
                Route::patch('niveles/{level}/orden', 'move');
                Route::delete('niveles/{level}', 'destroyLevel');
                Route::post('recalcular', 'recalc')->middleware('throttle:10,1');
            });
            // Encuesta de satisfacción: preguntas y resultados.
            Route::prefix('encuestas/{property}')->controller(\App\Http\Controllers\Web\SurveysController::class)->group(function () {
                Route::get('resultados', 'results');
                Route::post('preguntas', 'store');
                Route::put('preguntas/orden', 'reorder');
                Route::put('preguntas/{question}', 'update');
                Route::delete('preguntas/{question}', 'destroy');
            });
            Route::put('emails/{property}/{kind}', [\App\Http\Controllers\Web\GuestEmailsController::class, 'updateKind'])->whereIn('kind', \App\Modules\GuestEmails\GuestEmails::KINDS);
            Route::post('emails/{property}/{kind}/vista-previa', [\App\Http\Controllers\Web\GuestEmailsController::class, 'preview'])->whereIn('kind', \App\Modules\GuestEmails\GuestEmails::KINDS)->middleware('throttle:60,1');
            // WhatsApp al huésped: número de cada alojamiento y plantillas de Meta.
            Route::put('whatsapp/{property}', [WhatsAppController::class, 'saveAccount'])->middleware('throttle:10,1');
            Route::delete('whatsapp/{property}', [WhatsAppController::class, 'deleteAccount']);
            Route::put('whatsapp/{property}/{kind}', [WhatsAppController::class, 'saveTemplate'])->whereIn('kind', WhatsApp::KINDS);
            // Canales: conexión con Channex de cada alojamiento.
            Route::prefix('canales/{property}')->controller(\App\Http\Controllers\Web\ChannelsController::class)->group(function () {
                Route::post('/', 'connect')->middleware('throttle:10,1');
                Route::delete('/', 'disconnect');
                Route::put('activa', 'toggle');
                Route::post('estructura', 'structure')->middleware('throttle:10,1');
                Route::put('correspondencias', 'mapping');
                Route::post('enviar', 'push')->middleware('throttle:10,1');
                Route::post('recibir', 'pull')->middleware('throttle:20,1');
                Route::post('simular', 'simulate')->middleware('throttle:30,1');
                // Canales de venta (Booking.com, Expedia…) conectados desde aquí.
                Route::post('ventas/actualizar', 'salesRefresh')->middleware('throttle:20,1');
                Route::post('ventas/{code}', 'salesConnect')->whereIn('code', array_keys(\App\Modules\Channels\SalesChannels::LIST))->middleware('throttle:10,1');
                Route::delete('ventas/{code}', 'salesDisconnect')->whereIn('code', array_keys(\App\Modules\Channels\SalesChannels::LIST));
            });
            Route::post('equipo', [SettingsController::class, 'storeUser']);
            Route::put('equipo/{user}', [SettingsController::class, 'updateUser']);
            Route::delete('equipo/{user}/doble-factor', [SettingsController::class, 'resetTwoFactor']);
            Route::get('actividad', [\App\Http\Controllers\Web\ActivityController::class, 'index'])->name('activity');
            Route::post('suscripcion/metodo-pago', [\App\Http\Controllers\Web\SubscriptionController::class, 'setup']);
            Route::get('suscripcion/metodo-pago/ok', [\App\Http\Controllers\Web\SubscriptionController::class, 'setupDone']);
            Route::post('suscripcion/portal', [\App\Http\Controllers\Web\SubscriptionController::class, 'portal']);
            Route::put('suscripcion/datos', [\App\Http\Controllers\Web\SubscriptionController::class, 'details']);
            // Cobros a huéspedes: cuenta de cobro de cada sociedad.
            Route::post('cobros/{entity}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripe']);
            Route::get('cobros/{entity}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripe']); // refresh_url de Stripe
            Route::get('cobros/{entity}/stripe/vuelta', [\App\Http\Controllers\Web\PaymentAccountController::class, 'stripeReturn']);
            Route::put('cobros/{entity}/redsys', [\App\Http\Controllers\Web\PaymentAccountController::class, 'saveRedsys']);
            Route::delete('cobros/{entity}', [\App\Http\Controllers\Web\PaymentAccountController::class, 'disable']);
            // Cuenta de cobro propia de un alojamiento (manda sobre la de su sociedad).
            Route::post('cobros/alojamiento/{property}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripeForProperty']);
            Route::get('cobros/alojamiento/{property}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripeForProperty']);
            Route::get('cobros/alojamiento/{property}/stripe/vuelta', [\App\Http\Controllers\Web\PaymentAccountController::class, 'stripeReturnForProperty']);
            Route::put('cobros/alojamiento/{property}/redsys', [\App\Http\Controllers\Web\PaymentAccountController::class, 'saveRedsysForProperty']);
            Route::delete('cobros/alojamiento/{property}', [\App\Http\Controllers\Web\PaymentAccountController::class, 'disableForProperty']);
            Route::get('suscripcion/facturas/{charge}', [\App\Http\Controllers\Web\SubscriptionController::class, 'invoice'])->whereNumber('charge');
        });
    });
});
