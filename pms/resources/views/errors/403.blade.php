@extends('errors.layout', ['code' => '403'])
@section('title', __('No tienes acceso'))
@section('message', __('Tu usuario no tiene permiso para ver esto. Si crees que debería, pídeselo al propietario de la cuenta.'))
@section('actions')<button type="button" onclick="history.back()">{{ __('Volver') }}</button>@endsection
