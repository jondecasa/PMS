{{ __('Hola, :name:', ['name' => $name]) }}

{{ __('Te escribimos de :property para avisarte de que hemos cargado :amount en tu tarjeta :card, la que dejaste guardada al pagar tu reserva :code (del :arrival al :departure).', ['property' => $property, 'amount' => $amount, 'card' => $card, 'code' => $code, 'arrival' => $arrival, 'departure' => $departure]) }}

{{ __('Corresponde a cargos de tu estancia pendientes de pago. Si tienes cualquier duda, responde a este email o llámanos.') }}

{{ $property }}
