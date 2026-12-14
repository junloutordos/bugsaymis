@extends('emails.layouts.base')

@section('email-title', 'Your request tracking links')
@section('header-title', 'Your request tracking links')
@section('header-subtitle', 'Registrar Request Center')

@section('content')
<p>Keep these links private. Older links no longer work.</p>
@foreach ($links as $link)
<p><a href="{{ $link['url'] }}">{{ $link['number'] }}</a></p>
@endforeach
@endsection
