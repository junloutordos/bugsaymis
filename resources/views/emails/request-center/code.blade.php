@extends('emails.layouts.base')

@section('email-title', 'Your verification code')
@section('header-title', 'Your verification code')
@section('header-subtitle', 'Registrar Request Center')

@section('content')
<p>Enter this code to submit your request. It works for 10 minutes.</p>
<p style="font-size:30px;font-weight:700;letter-spacing:6px;color:#0A2A5E">{{ $code }}</p>
<p>If you did not ask for it, you can ignore this email.</p>
@endsection
