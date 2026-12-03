{{ __('Hola, :name:', ['name' => $name]) }}

@if ($preauth)
{{ __('Para tu estancia en :property necesitamos retener una fianza de :amount en tu tarjeta. No es un cobro: se libera al terminar la estancia si todo está en orden.', ['property' => $property, 'amount' => $amount]) }}
@else
{{ __('Puedes pagar :amount de tu reserva en :property de forma segura con tarjeta:', ['property' => $property, 'amount' => $amount]) }}
@endif

{{ $url }}

{{ __('El pago se hace en la página segura del banco o de Stripe (con verificación 3D Secure). Nunca te pediremos los datos de tu tarjeta por email ni por teléfono.') }}

{{ __('El enlace caduca en :days días.', ['days' => $days]) }}

{{ $property }}
