@extends('errors.layout', ['code' => '503'])
@section('title', __('Volvemos enseguida'))
@section('message', __('Estamos haciendo mejoras. La aplicación estará disponible de nuevo en unos minutos.'))
@section('actions')<button type="button" onclick="location.reload()">{{ __('Recargar') }}</button>@endsection
