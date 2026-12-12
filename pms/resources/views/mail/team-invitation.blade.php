{{ __('Hola, :name:', ['name' => $name]) }}

@if ($inviter)
{{ __(':inviter te ha dado acceso a :tenant en Kaku, el programa de gestión del alojamiento.', ['inviter' => $inviter, 'tenant' => $tenant]) }}
@else
{{ __('Te han dado acceso a :tenant en Kaku, el programa de gestión del alojamiento.', ['tenant' => $tenant]) }}
@endif

{{ __('Para entrar, elige tu contraseña con este enlace:') }}

{{ $url }}

{{ __('El enlace es personal y sirve una sola vez. Caduca en :days días; si caduca, pide que te lo reenvíen.', ['days' => $days]) }}

{{ __('Si no esperabas este email, ignóralo: sin elegir contraseña nadie puede entrar con tu cuenta.') }}
