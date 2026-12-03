@extends('errors.layout', ['code' => ''])
@section('title', __('No se ha podido completar la petición'))
@section('message', __('Revisa el enlace o vuelve a la página anterior.'))
@section('actions')<button type="button" onclick="history.back()">{{ __('Volver') }}</button>@endsection
