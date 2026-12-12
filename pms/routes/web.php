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
    Route::get('sign-in', [CentralLoginController::class, 'show'])->name('central');
    Route::post('sign-in', [CentralLoginController::class, 'go'])->middleware('throttle:20,1');
    // Aviso legal y política de privacidad.
    Route::get('legal-notice', [\App\Http\Controllers\Web\LegalController::class, 'notice'])->name('legal.notice');
    Route::get('privacy', [\App\Http\Controllers\Web\LegalController::class, 'privacy'])->name('legal.privacy');
    // Los precios están en la portada; la antigua página lleva a su sección.
    Route::get('pricing', fn () => redirect('/#precios', 301))->name('pricing');
});

/*
| Subdominio de cada cliente ({slug}.pms.example): recepción.
*/
Route::middleware('tenant')->group(function () {
    // Check-in online del huésped: público, con enlace secreto y límite de peticiones.
    Route::middleware('throttle:30,1')->group(function () {
        Route::get('checkin/{token}', [GuestCheckinController::class, 'show'])->name('guest.checkin');
        Route::post('checkin/{token}', [GuestCheckinController::class, 'store']);
        Route::post('checkin/{token}/pay', [GuestCheckinController::class, 'pay'])->middleware('throttle:10,1');
        // Encuesta de satisfacción del huésped.
        Route::get('survey/{token}', [\App\Http\Controllers\Web\GuestSurveyController::class, 'show']);
        Route::post('survey/{token}', [\App\Http\Controllers\Web\GuestSurveyController::class, 'store'])->middleware('throttle:10,1');
    });

    // Pago con tarjeta del huésped: público, con enlace secreto.
    Route::middleware('throttle:60,1')->prefix('pay/{token}')->group(function () {
        Route::get('/', [\App\Http\Controllers\Web\PublicPaymentController::class, 'show']);
        Route::post('start', [\App\Http\Controllers\Web\PublicPaymentController::class, 'start']);
        Route::post('retry', [\App\Http\Controllers\Web\PublicPaymentController::class, 'retry'])->middleware('throttle:10,1');
        Route::get('ok', [\App\Http\Controllers\Web\PublicPaymentController::class, 'back']);
        Route::get('ko', [\App\Http\Controllers\Web\PublicPaymentController::class, 'back']);
        Route::post('notification', [\App\Http\Controllers\Web\PublicPaymentController::class, 'notify']); // Redsys, servidor a servidor
        Route::match(['get', 'post'], 'simulated', [\App\Http\Controllers\Web\PublicPaymentController::class, 'simulated']);
    });
    // Ruta antigua de la notificación de Redsys: los pagos ya iniciados la llevan en su firma.
    Route::post('pago/{token}/notificacion', [\App\Http\Controllers\Web\PublicPaymentController::class, 'notify'])->middleware('throttle:60,1');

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
    Route::get('product-photo/{product}/{file}', [\App\Http\Controllers\Web\ProductsController::class, 'photo'])
        ->where('file', 'product-[a-z0-9]{12}\.webp')->middleware('throttle:600,1');

    // Fotos de las unidades: públicas para el motor de reservas.
    Route::get('photos/{photo}/{size?}', [\App\Http\Controllers\Web\UnitPhotoController::class, 'show'])
        ->where('size', 'mini')->middleware('throttle:600,1');

    // Invitación al equipo: elegir la contraseña con el enlace del email.
    Route::get('invitation/{token}', [\App\Http\Controllers\Web\InvitationController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:30,1');
    Route::post('invitation/{token}', [\App\Http\Controllers\Web\InvitationController::class, 'accept'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:10,1');

    Route::get('login', [SessionController::class, 'create'])->name('login');
    Route::post('login', [SessionController::class, 'store'])->middleware('throttle:10,1');
    // Segundo paso con el doble factor: el código de la app o uno de recuperación.
    Route::get('login/code', [SessionController::class, 'challenge'])->name('login.two-factor');
    Route::post('login/code', [SessionController::class, 'verify'])->middleware('throttle:10,1');

    Route::middleware(['auth', 'tenant.user', 'property.access', 'two.factor'])->group(function () {
        Route::post('logout', [SessionController::class, 'destroy'])->name('logout');
        Route::post('language', [SessionController::class, 'locale'])->name('locale');
        // Perfil propio: nombre, idioma, contraseña y doble factor.
        // Cuentas demo: cambiar de usuario para ver cada perfil (fuera de la demo, 404).
        Route::post('demo/user', [\App\Http\Controllers\Web\DemoController::class, 'switchUser'])->middleware('throttle:30,1');
        Route::get('profile', [\App\Http\Controllers\Web\ProfileController::class, 'show'])->name('profile');
        Route::put('profile', [\App\Http\Controllers\Web\ProfileController::class, 'update']);
        Route::put('profile/password', [\App\Http\Controllers\Web\ProfileController::class, 'password'])->middleware('throttle:6,1');
        Route::post('profile/two-factor', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorStart'])->middleware('throttle:6,1');
        Route::post('profile/two-factor/confirm', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorConfirm'])->middleware('throttle:10,1');
        Route::post('profile/two-factor/codes', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorCodes'])->middleware('throttle:6,1');
        Route::delete('profile/two-factor', [\App\Http\Controllers\Web\ProfileController::class, 'twoFactorDisable'])->middleware('throttle:6,1');

        // Inicio según el rol (recepción -> Hoy, limpieza -> tablero, contabilidad -> facturas).
        Route::get('/', fn () => redirect(Roles::home(request()->user()->role)))->name('home');
        Route::get('no-access', fn () => Inertia::render('NoAccess'))->name('no-access');
        Route::post('property', [FrontDeskController::class, 'selectProperty'])->name('property.select');

        // Recepción: consultar.
        Route::middleware('can:frontdesk.view')->group(function () {
            Route::get('today', [FrontDeskController::class, 'today'])->name('today');
            Route::get('planning', [FrontDeskController::class, 'planning'])->name('planning');
            Route::get('reservations/{reservation}', [FrontDeskController::class, 'show'])->name('reservations.show');
            // Reservas de grupo: lista, ficha y rooming list en CSV.
            Route::get('groups', [\App\Http\Controllers\Web\GroupsController::class, 'index'])->name('groups');
            Route::get('groups/{group}', [\App\Http\Controllers\Web\GroupsController::class, 'show'])->whereUuid('group');
            Route::get('groups/{group}/rooming.csv', [\App\Http\Controllers\Web\GroupsController::class, 'csv'])->whereUuid('group');
            // Fichas de cliente: lista, buscador del alta de reservas y ficha con historial.
            Route::get('customers', [\App\Http\Controllers\Web\CustomersController::class, 'index'])->name('customers');
            Route::get('customers/search', [\App\Http\Controllers\Web\CustomersController::class, 'lookup'])->middleware('throttle:120,1');
            Route::get('customers/{customer}', [\App\Http\Controllers\Web\CustomersController::class, 'show'])->whereUuid('customer');
            // Mensajes con los huéspedes (WhatsApp, OTA y email).
            Route::get('messages', [\App\Http\Controllers\Web\MessagesController::class, 'index'])->name('messages');
        });

        // Recepción: operar reservas.
        Route::middleware('can:reservations.manage')->group(function () {
            Route::post('reservations', [FrontDeskController::class, 'store'])->name('reservations.store');
            Route::get('quote', [\App\Http\Controllers\Web\RatesController::class, 'quote'])->middleware('throttle:120,1');
            Route::get('free-units', \App\Http\Controllers\Web\AvailabilityController::class)->middleware('throttle:120,1');
            Route::patch('reservations/{reservation}/move', [FrontDeskController::class, 'move'])->name('reservations.move');
            Route::post('reservations/{reservation}/checkin', [FrontDeskController::class, 'checkIn'])->name('reservations.checkin');
            Route::post('reservations/{reservation}/checkout', [FrontDeskController::class, 'checkOut'])->name('reservations.checkout');
            Route::post('reservations/{reservation}/cancel', [FrontDeskController::class, 'cancel'])->name('reservations.cancel');
            Route::post('reservations/{reservation}/no-show', [\App\Http\Controllers\Web\ChannelBookingController::class, 'noShow'])->middleware('throttle:20,1');
            Route::post('reservations/{reservation}/invalid-card', [\App\Http\Controllers\Web\ChannelBookingController::class, 'invalidCard'])->middleware('throttle:20,1');
            Route::post('reservations/{reservation}/cancel-invalid-card', [\App\Http\Controllers\Web\ChannelBookingController::class, 'cancelInvalidCard'])->middleware('throttle:20,1');
            Route::delete('reservations/{reservation}/channel-notice', [\App\Http\Controllers\Web\ChannelBookingController::class, 'resolve']);
            Route::get('reservations/{reservation}/guests', [FrontDeskController::class, 'guests'])->name('reservations.guests');
            Route::post('reservations/{reservation}/checkin-link', [FrontDeskController::class, 'checkinLink'])->name('reservations.checkin-link');
            Route::post('reservations/{reservation}/ses-report', [FrontDeskController::class, 'resendTravellerReport'])->name('reservations.ses');
            Route::post('reservations/{reservation}/ses-booking/{communication}', [FrontDeskController::class, 'retrySesBooking'])->name('reservations.ses-booking');
            Route::post('reservations/{reservation}/emails', [\App\Http\Controllers\Web\GuestEmailsController::class, 'send'])->middleware('throttle:20,1');
            Route::post('reservations/{reservation}/whatsapp', [WhatsAppController::class, 'send'])->middleware('throttle:20,1');
            Route::post('messages/{reservation}', [\App\Http\Controllers\Web\MessagesController::class, 'send'])->middleware('throttle:30,1');
            Route::post('messages/{reservation}/unread', [\App\Http\Controllers\Web\MessagesController::class, 'unread']);
            Route::post('reservations/{reservation}/whatsapp/reply', [WhatsAppController::class, 'reply'])->middleware('throttle:30,1');
            Route::get('reservations/{reservation}/whatsapp/link', [WhatsAppController::class, 'link'])->middleware('throttle:30,1');
            Route::patch('reservations/{reservation}/language', [\App\Http\Controllers\Web\GuestEmailsController::class, 'locale']);
            Route::get('groups/available', [\App\Http\Controllers\Web\GroupsController::class, 'available'])->middleware('throttle:120,1');
            Route::post('groups', [\App\Http\Controllers\Web\GroupsController::class, 'store']);
            Route::put('groups/{group}/rooming', [\App\Http\Controllers\Web\GroupsController::class, 'rooming']);
            Route::post('groups/{group}/rooms', [\App\Http\Controllers\Web\GroupsController::class, 'addRoom']);
            Route::post('groups/{group}/cancel', [\App\Http\Controllers\Web\GroupsController::class, 'cancel']);
            Route::put('customers/{customer}', [\App\Http\Controllers\Web\CustomersController::class, 'update']);
            Route::post('customers/{customer}/merge', [\App\Http\Controllers\Web\CustomersController::class, 'merge']);
            Route::put('customers/{customer}/club', [\App\Http\Controllers\Web\CustomersController::class, 'club']);
        });

        // Calendario de precios: precio por noche de cada tipología y fecha. Está dentro de
        // Configuración, pero con su propio permiso (recepción puede cambiar precios).
        Route::middleware('can:rates.manage')->group(function () {
            // Precios (ARI): temporadas pintadas, tarifas por canal, costes y calendario día a día.
            Route::controller(\App\Http\Controllers\Web\PricesController::class)->prefix('settings/prices')->group(function () {
                Route::get('/', 'seasons')->name('prices');
                Route::post('seasons', 'storeSeason');
                Route::put('seasons/{season}', 'updateSeason');
                Route::delete('seasons/{season}', 'destroySeason');
                Route::post('paint', 'paint');
                Route::get('rates', 'tariffs');
                Route::put('rates', 'saveTariff');
                Route::get('costs', 'costs');
                Route::post('costs', 'storeCost');
                Route::put('costs/{cost}', 'updateCost');
                Route::delete('costs/{cost}', 'destroyCost');
                Route::get('compare', 'compare');
                Route::get('restrictions', 'restrictions');
                Route::post('restrictions', 'storeRestriction');
                Route::post('restrictions/clear', 'clearRestrictions');
                Route::put('restrictions/{restriction}', 'updateRestriction');
                Route::delete('restrictions/{restriction}', 'destroyRestriction');
            });
            Route::get('settings/prices/calendar', [\App\Http\Controllers\Web\RatesCalendarController::class, 'index'])->name('rates');
            Route::post('settings/prices', [\App\Http\Controllers\Web\RatesCalendarController::class, 'update'])->name('rates.update');
            // Dirección antigua: los enlaces guardados siguen funcionando.
            Route::get('rates', fn (\Illuminate\Http\Request $request) => redirect()->to('/settings/prices/calendar'.($request->getQueryString() ? '?'.$request->getQueryString() : '')));
        });

        // Cobros con tarjeta (enlace de pago, fianzas).
        Route::middleware('can:folio.manage')->group(function () {
            Route::post('reservations/{reservation}/card-payments', [\App\Http\Controllers\Web\GuestPaymentController::class, 'store']);
            Route::post('card-payments/{payment}/capture', [\App\Http\Controllers\Web\GuestPaymentController::class, 'capture']);
            Route::post('card-payments/{payment}/release', [\App\Http\Controllers\Web\GuestPaymentController::class, 'release']);
            Route::post('saved-cards/{savedCard}/charge', [\App\Http\Controllers\Web\GuestPaymentController::class, 'chargeSaved'])->middleware('throttle:20,1');
            Route::delete('saved-cards/{savedCard}', [\App\Http\Controllers\Web\GuestPaymentController::class, 'revokeCard']);
        });
        Route::post('card-payments/{payment}/refund', [\App\Http\Controllers\Web\GuestPaymentController::class, 'refund'])->middleware('can:payments.refund');

        // Ficha: cargos y cobros.
        Route::middleware('can:folio.manage')->group(function () {
            Route::post('reservations/{reservation}/payment', [FrontDeskController::class, 'pay'])->name('reservations.pay');
            Route::post('reservations/{reservation}/charges', [FrontDeskController::class, 'addCharge'])->name('reservations.charges.store');
            Route::post('groups/{group}/payment', [\App\Http\Controllers\Web\GroupsController::class, 'pay']);
            Route::post('reservations/{reservation}/products', [FrontDeskController::class, 'addProduct'])->name('reservations.products.store');
            Route::post('charges/{charge}/void', [FrontDeskController::class, 'voidCharge'])->name('charges.void');
            Route::post('reservations/{reservation}/tourist-tax', [\App\Http\Controllers\Web\TouristTaxController::class, 'recalc']);
            // Caja por turno y usuario: apertura, entradas y salidas, cierre con recuento.
            Route::get('cash', [\App\Http\Controllers\Web\CashController::class, 'index'])->name('cash');
            Route::post('cash/open', [\App\Http\Controllers\Web\CashController::class, 'open']);
            Route::post('cash/{shift}/movements', [\App\Http\Controllers\Web\CashController::class, 'movement'])->whereUuid('shift');
            Route::post('cash/{shift}/close', [\App\Http\Controllers\Web\CashController::class, 'close'])->whereUuid('shift');
        });
        Route::put('cash/settings/{property}', [\App\Http\Controllers\Web\CashController::class, 'settings'])->middleware('can:settings')->whereUuid('property');

        // Limpieza.
        Route::middleware('can:housekeeping')->group(function () {
            Route::get('housekeeping', [FrontDeskController::class, 'housekeepingBoard'])->name('housekeeping');
            Route::patch('units/{unit}/housekeeping', [FrontDeskController::class, 'housekeeping'])->name('units.housekeeping');
            // Parte diario de gobernanta.
            Route::get('housekeeping/report', [HousekeepingReportController::class, 'show'])->name('housekeeping.report');
            Route::put('housekeeping/report/{unit}/task', [HousekeepingReportController::class, 'task'])->name('housekeeping.task');
            Route::put('housekeeping/report/{unit}/note', [HousekeepingReportController::class, 'note'])->name('housekeeping.note');
        });

        // Informes (y su exportación a CSV para Excel).
        Route::middleware('can:reports.view')->group(function () {
            Route::get('reports', [\App\Http\Controllers\Web\ReportsController::class, 'index'])->name('reports');
            Route::get('reports/{report}.csv', [\App\Http\Controllers\Web\ReportsController::class, 'export'])->middleware('throttle:30,1');
            Route::get('reports/ine/{property}.xml', [\App\Http\Controllers\Web\ReportsController::class, 'ineXml'])->middleware('throttle:30,1')->whereUuid('property');
            Route::put('reports/ine/{property}', [\App\Http\Controllers\Web\ReportsController::class, 'ineSettings'])->middleware('can:settings')->whereUuid('property');
        });

        // Facturación (Verifactu).
        Route::get('invoices', [InvoiceController::class, 'index'])->middleware('can:invoices.view')->name('invoices');
        Route::get('invoices/new', [InvoiceController::class, 'create'])->middleware('can:invoices.issue')->name('invoices.create');
        Route::post('invoices', [InvoiceController::class, 'store'])->middleware('can:invoices.issue')->name('invoices.store');
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->middleware('can:invoices.view')->name('invoices.show');
        Route::post('reservations/{reservation}/invoice', [InvoiceController::class, 'storeForReservation'])->middleware('can:invoices.issue')->name('reservations.invoice');
        Route::post('groups/{group}/invoice', [\App\Http\Controllers\Web\GroupsController::class, 'invoice'])->middleware('can:invoices.issue');
        Route::post('invoices/{invoice}/rectify', [InvoiceController::class, 'rectify'])->middleware('can:invoices.correct')->name('invoices.rectify');
        Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])->middleware('can:invoices.correct')->name('invoices.void');
        Route::post('invoices/{invoice}/resubmit', [InvoiceController::class, 'resubmit'])->middleware('can:invoices.correct')->name('invoices.resubmit');
        Route::post('invoices/{invoice}/ticketbai/resend', [InvoiceController::class, 'resendTicketBai'])->middleware('can:invoices.correct')->name('invoices.tbai.resend');
        Route::post('invoices/{invoice}/ticketbai/correct', [InvoiceController::class, 'correctTicketBai'])->middleware('can:invoices.correct')->name('invoices.tbai.correct');

        // Plataforma: clientes, cobros y tarifas de Kaku (solo en la cuenta que factura la suscripción).
        Route::middleware('can:platform')->prefix('platform')->group(function () {
            Route::get('/', [\App\Http\Controllers\Web\PlatformController::class, 'index'])->name('platform');
            Route::post('customers', [\App\Http\Controllers\Web\PlatformController::class, 'store'])->middleware('throttle:10,1');
            Route::get('customers/{client}', [\App\Http\Controllers\Web\PlatformController::class, 'show'])->whereUuid('client');
            Route::put('customers/{client}/status', [\App\Http\Controllers\Web\PlatformController::class, 'status'])->whereUuid('client');
            Route::put('customers/{client}/price-list', [\App\Http\Controllers\Web\PlatformController::class, 'plan'])->whereUuid('client');
            Route::put('customers/{client}/css', [\App\Http\Controllers\Web\PlatformController::class, 'css'])->whereUuid('client');
            Route::post('customers/{client}/properties', [\App\Http\Controllers\Web\PlatformController::class, 'storeProperty'])->whereUuid('client')->middleware('throttle:20,1');
            Route::put('customers/{client}/properties/{property}/price-list', [\App\Http\Controllers\Web\PlatformController::class, 'propertyPlan'])->whereUuid(['client', 'property']);
            Route::post('payments/{charge}/retry', [\App\Http\Controllers\Web\PlatformController::class, 'retry'])->middleware('throttle:10,1');
            Route::get('price-lists', [\App\Http\Controllers\Web\PlatformController::class, 'priceLists']);
            Route::post('price-lists', [\App\Http\Controllers\Web\PlatformController::class, 'storePriceList']);
            Route::put('price-lists/{version}/current', [\App\Http\Controllers\Web\PlatformController::class, 'currentPriceList']);
            Route::delete('price-lists/{version}', [\App\Http\Controllers\Web\PlatformController::class, 'destroyPriceList']);
        });

        // Configuración del cliente: solo administradores (propietario con acceso a todo).
        Route::middleware('can:admin')->prefix('settings')->group(function () {
            Route::get('/', [SettingsController::class, 'index'])->name('settings');
            // Configuración → Demo: «Demo apartamentos» y «Demo hotel», con las fechas de hoy.
            Route::post('demo/{space}', [\App\Http\Controllers\Web\DemoController::class, 'regenerate'])->whereIn('space', ['apartments', 'hotel'])->middleware('throttle:6,1');
            Route::post('companies', [SettingsController::class, 'storeEntity']);
            Route::put('companies/{entity}', [SettingsController::class, 'updateEntity']);
            // Sistema fiscal de la sociedad: Verifactu o TicketBAI (territorio y certificado de firma).
            Route::put('companies/{entity}/tax', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'update']);
            Route::post('companies/{entity}/certificate', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'storeCertificate'])->middleware('throttle:10,1');
            Route::post('companies/{entity}/test-certificate', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'testCertificate'])->middleware('throttle:6,1');
            Route::delete('companies/{entity}/certificate', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'destroyCertificate']);
            // Credenciales del servicio web de SES.Hospedajes (parte de viajeros).
            Route::put('companies/{entity}/ses', [\App\Http\Controllers\Web\FiscalSettingsController::class, 'updateSes']);
            Route::post('properties', [SettingsController::class, 'storeProperty']);
            Route::put('properties/{property}', [SettingsController::class, 'updateProperty']);
            Route::post('room-types', [SettingsController::class, 'storeUnitType']);
            Route::put('room-types/{unitType}', [SettingsController::class, 'updateUnitType']);
            Route::delete('room-types/{unitType}', [SettingsController::class, 'destroyUnitType']);
            Route::post('properties/{property}/units', [SettingsController::class, 'storeUnits']);
            Route::put('units/{unit}', [SettingsController::class, 'updateUnit']);
            Route::patch('units/{unit}/maintenance', [SettingsController::class, 'unitMaintenance']);
            Route::patch('units/{unit}/order', [SettingsController::class, 'moveUnit']);
            Route::delete('units/{unit}', [SettingsController::class, 'destroyUnit']);
            Route::post('units/{unit}/photos', [\App\Http\Controllers\Web\UnitPhotoController::class, 'store'])->middleware('throttle:30,1');
            Route::patch('photos/{photo}/order', [\App\Http\Controllers\Web\UnitPhotoController::class, 'move']);
            Route::delete('photos/{photo}', [\App\Http\Controllers\Web\UnitPhotoController::class, 'destroy']);
            // Planes de tarifa y recargo de fin de semana de cada alojamiento.
            Route::put('rates/property/{property}', [\App\Http\Controllers\Web\RatesController::class, 'updateProperty']);
            Route::post('rates/plans', [\App\Http\Controllers\Web\RatesController::class, 'storePlan']);
            Route::put('rates/plans/{plan}', [\App\Http\Controllers\Web\RatesController::class, 'updatePlan']);
            Route::delete('rates/plans/{plan}', [\App\Http\Controllers\Web\RatesController::class, 'destroyPlan']);
            // Motor de reservas de la web de cada alojamiento.
            Route::put('booking-engine/{property}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'update']);
            Route::put('booking-engine/{property}/design', [\App\Http\Controllers\Web\BookingSettingsController::class, 'design']);
            Route::post('booking-engine/{property}/image/{kind}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'image'])->whereIn('kind', ['logo', 'hero'])->middleware('throttle:30,1');
            Route::delete('booking-engine/{property}/image/{kind}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'removeImage'])->whereIn('kind', ['logo', 'hero']);
            Route::post('booking-engine/{property}/promotions', [\App\Http\Controllers\Web\BookingSettingsController::class, 'storePromo']);
            Route::put('booking-engine/promotions/{promo}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'updatePromo']);
            Route::delete('booking-engine/promotions/{promo}', [\App\Http\Controllers\Web\BookingSettingsController::class, 'destroyPromo']);
            // Tasa turística de cada alojamiento (comunidad, importe y reglas).
            Route::put('tourist-tax/{property}', [\App\Http\Controllers\Web\TouristTaxController::class, 'update']);
            // Catálogo de productos y extras de cada alojamiento.
            Route::post('products/{property}', [\App\Http\Controllers\Web\ProductsController::class, 'store']);
            Route::put('products/{product}', [\App\Http\Controllers\Web\ProductsController::class, 'update']);
            Route::patch('products/{product}/order', [\App\Http\Controllers\Web\ProductsController::class, 'move']);
            Route::delete('products/{product}', [\App\Http\Controllers\Web\ProductsController::class, 'destroy']);
            Route::post('products/{product}/photo', [\App\Http\Controllers\Web\ProductsController::class, 'image'])->middleware('throttle:30,1');
            Route::delete('products/{product}/photo', [\App\Http\Controllers\Web\ProductsController::class, 'removeImage']);
            // Emails al huésped: cuándo se envía cada uno y con qué texto.
            Route::put('emails/{property}', [\App\Http\Controllers\Web\GuestEmailsController::class, 'updateProperty']);
            // Correo de cada alojamiento: cuenta (SMTP/IMAP), alertas y recibidos.
            Route::prefix('mail')->controller(\App\Http\Controllers\Web\MailController::class)->group(function () {
                Route::put('{property}', 'saveAccount')->middleware('throttle:20,1');
                Route::delete('{property}', 'deleteAccount');
                Route::post('{property}/test-send', 'testSmtp')->middleware('throttle:10,1');
                Route::post('{property}/test-inbox', 'testImap')->middleware('throttle:10,1');
                Route::put('{property}/alerts/{kind}', 'saveAlert')->whereIn('kind', array_keys(\App\Modules\Mail\MailAlerts::KINDS));
                Route::put('messages/{message}/read', 'markRead');
            });
            // Club de fidelización: el club, sus niveles y el recálculo.
            Route::prefix('club')->controller(\App\Http\Controllers\Web\LoyaltyController::class)->group(function () {
                Route::put('/', 'saveClub');
                Route::post('levels', 'storeLevel');
                Route::put('levels/{level}', 'updateLevel');
                Route::patch('levels/{level}/order', 'move');
                Route::delete('levels/{level}', 'destroyLevel');
                Route::post('recalculate', 'recalc')->middleware('throttle:10,1');
            });
            // Encuesta de satisfacción: preguntas y resultados.
            Route::prefix('surveys/{property}')->controller(\App\Http\Controllers\Web\SurveysController::class)->group(function () {
                Route::get('results', 'results');
                Route::post('questions', 'store');
                Route::put('questions/order', 'reorder');
                Route::put('questions/{question}', 'update');
                Route::delete('questions/{question}', 'destroy');
            });
            Route::put('emails/{property}/{kind}', [\App\Http\Controllers\Web\GuestEmailsController::class, 'updateKind'])->whereIn('kind', \App\Modules\GuestEmails\GuestEmails::KINDS);
            Route::post('emails/{property}/{kind}/preview', [\App\Http\Controllers\Web\GuestEmailsController::class, 'preview'])->whereIn('kind', \App\Modules\GuestEmails\GuestEmails::KINDS)->middleware('throttle:60,1');
            // WhatsApp al huésped: número de cada alojamiento y plantillas de Meta.
            Route::put('whatsapp/{property}', [WhatsAppController::class, 'saveAccount'])->middleware('throttle:10,1');
            Route::delete('whatsapp/{property}', [WhatsAppController::class, 'deleteAccount']);
            Route::put('whatsapp/{property}/{kind}', [WhatsAppController::class, 'saveTemplate'])->whereIn('kind', WhatsApp::KINDS);
            // Canales: conexión con Channex de cada alojamiento.
            Route::prefix('channels/{property}')->controller(\App\Http\Controllers\Web\ChannelsController::class)->group(function () {
                Route::post('/', 'connect')->middleware('throttle:10,1');
                Route::delete('/', 'disconnect');
                Route::put('active', 'toggle');
                Route::post('structure', 'structure')->middleware('throttle:10,1');
                Route::put('mappings', 'mapping');
                Route::post('send', 'push')->middleware('throttle:10,1');
                Route::post('receive', 'pull')->middleware('throttle:20,1');
                Route::post('simulate', 'simulate')->middleware('throttle:30,1');
                // Canales de venta (Booking.com, Expedia…) conectados desde aquí.
                Route::post('sales/update', 'salesRefresh')->middleware('throttle:20,1');
                Route::post('sales/{code}', 'salesConnect')->whereIn('code', array_keys(\App\Modules\Channels\SalesChannels::LIST))->middleware('throttle:10,1');
                Route::delete('sales/{code}', 'salesDisconnect')->whereIn('code', array_keys(\App\Modules\Channels\SalesChannels::LIST));
            });
            Route::post('team', [SettingsController::class, 'storeUser']);
            Route::put('team/{user}', [SettingsController::class, 'updateUser']);
            Route::delete('team/{user}/two-factor', [SettingsController::class, 'resetTwoFactor']);
            Route::post('team/{user}/invitation', [SettingsController::class, 'resendInvitation'])->middleware('throttle:10,1');
            Route::delete('team/{user}/invitation', [SettingsController::class, 'cancelInvitation']);
            Route::get('activity', [\App\Http\Controllers\Web\ActivityController::class, 'index'])->name('activity');
            Route::post('subscription/payment-method', [\App\Http\Controllers\Web\SubscriptionController::class, 'setup']);
            Route::get('subscription/payment-method/ok', [\App\Http\Controllers\Web\SubscriptionController::class, 'setupDone']);
            Route::post('subscription/portal', [\App\Http\Controllers\Web\SubscriptionController::class, 'portal']);
            Route::put('subscription/details', [\App\Http\Controllers\Web\SubscriptionController::class, 'details']);
            // Cobros a huéspedes: cuenta de cobro de cada sociedad.
            Route::post('payments/{entity}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripe']);
            Route::get('payments/{entity}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripe']); // refresh_url de Stripe
            Route::get('payments/{entity}/stripe/return', [\App\Http\Controllers\Web\PaymentAccountController::class, 'stripeReturn']);
            Route::put('payments/{entity}/redsys', [\App\Http\Controllers\Web\PaymentAccountController::class, 'saveRedsys']);
            Route::delete('payments/{entity}', [\App\Http\Controllers\Web\PaymentAccountController::class, 'disable']);
            // Cuenta de cobro propia de un alojamiento (manda sobre la de su sociedad).
            Route::post('payments/property/{property}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripeForProperty']);
            Route::get('payments/property/{property}/stripe', [\App\Http\Controllers\Web\PaymentAccountController::class, 'connectStripeForProperty']);
            Route::get('payments/property/{property}/stripe/return', [\App\Http\Controllers\Web\PaymentAccountController::class, 'stripeReturnForProperty']);
            Route::put('payments/property/{property}/redsys', [\App\Http\Controllers\Web\PaymentAccountController::class, 'saveRedsysForProperty']);
            Route::delete('payments/property/{property}', [\App\Http\Controllers\Web\PaymentAccountController::class, 'disableForProperty']);
            Route::get('subscription/invoices/{charge}', [\App\Http\Controllers\Web\SubscriptionController::class, 'invoice'])->whereNumber('charge');
        });
    });
});
