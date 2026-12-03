@extends('errors.layout', ['code' => '500'])
@section('title', __('Algo ha fallado'))
@section('message', __('Ha ocurrido un error inesperado. Ya lo tenemos registrado; vuelve a intentarlo en unos minutos.'))
@section('actions')<button type="button" onclick="location.reload()">{{ __('Recargar') }}</button>@endsection
