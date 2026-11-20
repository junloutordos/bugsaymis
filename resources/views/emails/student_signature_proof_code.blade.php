@extends('emails.layouts.base')

@section('header-title')Verification Code
@endsection
@section('header-subtitle', 'Digital Signature')

@section('content')
<p class="greeting">Dear <strong>{{ $student->full_name }}</strong>,</p>
<p class="lead">Use this code to confirm a change to your digital signature PIN or image in Atlas. It expires in 10 minutes and works once.</p>

<div class="amount-box">
    <p class="amount-label">Verification code</p>
    <p class="amount-value" style="letter-spacing:.3em;">{{ $code }}</p>
</div>

<div class="callout callout-amber">
    <div class="callout-title">Not you?</div>
    If you did not ask for this code, do not share it with anyone. Someone may be using your signed-in session; sign out and tell your adviser or the ICT Unit.
</div>
@endsection
