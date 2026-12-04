Nueva petición de demo desde la portada.

Nombre: {{ $lead['name'] }}
Email: {{ $lead['email'] }}
Teléfono: {{ $lead['phone'] ?: '—' }}
Alojamiento: {{ $lead['property'] ?: '—' }}
Tipo: {{ $lead['type_label'] ?: '—' }}
Unidades: {{ $lead['units'] ?: '—' }}
Idioma de la página: {{ $lead['locale'] }}

{{ $lead['message'] ?: '(sin mensaje)' }}

Responde a este email para escribir directamente al interesado.
