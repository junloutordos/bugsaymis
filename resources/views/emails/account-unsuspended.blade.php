@extends('emails.layouts.base')

@section('header-title', 'Account reinstated')
@section('header-subtitle', 'Account notice')
@section('preheader', 'Your account access has been restored.')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>

<p class="lead">Your account suspension has been lifted. You can sign in again as usual.</p>
@endsection
