@extends('errors.layout')

@section('code', '500')
@section('title', 'Something went wrong')
@section('message')
    <p>An unexpected error stopped this request. Try again in a moment. If it keeps happening, contact your LDMS admin.</p>
@endsection
