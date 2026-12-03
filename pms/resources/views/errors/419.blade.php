@extends('errors.layout', ['code' => '419'])
@section('title', __('La página ha caducado'))
@section('message', __('Por seguridad, la sesión del formulario caducó. Recarga la página y vuelve a intentarlo.'))
@section('actions')<button type="button" onclick="location.reload()">{{ __('Recargar') }}</button>@endsection
