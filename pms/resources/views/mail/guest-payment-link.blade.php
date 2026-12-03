Hola, {{ $name }}:

@if ($preauth)
Para tu estancia en {{ $property }} necesitamos retener una fianza de {{ $amount }} € en tu tarjeta. No es un cobro: se libera al terminar la estancia si todo está en orden.
@else
Puedes pagar {{ $amount }} € de tu reserva en {{ $property }} de forma segura con tarjeta:
@endif

{{ $url }}

El pago se hace en la página segura del banco o de Stripe (con verificación 3D Secure). Nunca te pediremos los datos de tu tarjeta por email ni por teléfono.

El enlace caduca en {{ $days }} días.

{{ $property }}
