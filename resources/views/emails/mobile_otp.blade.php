@extends('emails.layouts.base')

@section('header-title','Email Verification')
@section('header-subtitle', 'AtlasGo')
@section('preheader', 'Your AtlasGo verification code. It expires in 15 minutes.')

@section('content')
<p class="greeting">Hello <strong>{{ $name }}</strong>,</p>
<p class="lead">Thank you for registering with AtlasGo. Use the verification code below to activate your account.</p>

<div class="code-box">
    <p class="code-label">Verification code</p>
    <p class="code-value">{{ $otp }}</p>
</div>

<p class="muted">The code expires in <strong>15 minutes</strong>. Don't share it with anyone — PSHS-CRC will never ask for it.</p>
<p class="muted">If you didn't register for AtlasGo, you can ignore this email.</p>
@endsection
