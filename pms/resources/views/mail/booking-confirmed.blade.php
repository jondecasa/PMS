{{ __('Hola, :name:', ['name' => $name]) }}

{{ __('Tu reserva en :property está confirmada. ¡Gracias!', ['property' => $property]) }}

{{ __('Localizador') }}: {{ $code }}
{{ __('Llegada') }}: {{ $arrival }}
{{ __('Salida') }}: {{ $departure }}
{{ trans_choice(':n noche|:n noches', $nights, ['n' => $nights]) }} · {{ $room }}
{{ __('Personas') }}: {{ $adults }}@if ($children) + {{ trans_choice(':n niño|:n niños', $children, ['n' => $children]) }}@endif

@if (count($extras))
{{ __('Extras') }}:
@foreach ($extras as $e)
- {{ $e }}
@endforeach

@endif
{{ __('Total de la estancia') }}: {{ $total }}
{{ __('Pagado') }}: {{ $paid }}
@if ($pending)
{{ __('Pendiente (se paga en el alojamiento)') }}: {{ $pending }}
@endif
@if ($notes)

{{ __('Tus comentarios') }}: {{ $notes }}
@endif

{{ __('Si tienes cualquier duda, responde a este email.') }}

{{ $property }}
@if ($address)
{{ $address }}
@endif
