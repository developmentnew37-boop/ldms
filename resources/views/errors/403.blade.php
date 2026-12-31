@extends('errors.layout')

@section('code', '403')
@section('title', 'Access denied')
@section('message')
    @php
        $detail = trim((string) ($exception->getMessage() ?? ''));
    @endphp
    @if ($detail !== '' && $detail !== 'This action is unauthorized.')
        <p>{{ $detail }}</p>
    @else
        <p>You do not have permission for this page or batch. Ask an admin, or return to your own desk.</p>
    @endif
@endsection
