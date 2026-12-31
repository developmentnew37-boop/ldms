@extends('errors.layout')

@section('code', '429')
@section('title', 'Too many requests')
@section('message')
    <p>This desk is receiving requests too quickly. Wait a moment, then try your batches or domains action again.</p>
@endsection
