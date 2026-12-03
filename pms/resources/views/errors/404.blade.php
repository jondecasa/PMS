@extends('errors.layout', ['code' => '404'])
@section('title', __('No encontramos esta página'))
@section('message', __('Puede que el enlace esté mal escrito o que la página ya no exista.'))
@section('actions')<button type="button" onclick="history.back()">{{ __('Volver') }}</button>@endsection
