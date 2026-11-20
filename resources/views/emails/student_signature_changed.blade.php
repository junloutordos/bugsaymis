@extends('emails.layouts.base')

@section('header-title')Signature Security
@endsection
@section('header-subtitle', 'Digital Signature')

@section('content')
<p class="greeting">Dear <strong>{{ $student->full_name }}</strong>,</p>
<p class="lead">
    <strong>{{ $what }}</strong> on your Atlas student account.
    If this was you, no action is needed.
</p>

<table class="details" role="presentation">
    <tr><td class="lbl">What happened</td><td class="val">{{ $what }}</td></tr>
    <tr><td class="lbl">When</td><td class="val">{{ $when }}</td></tr>
    @if ($ip)
    <tr><td class="lbl">From</td><td class="val">{{ $ip }}</td></tr>
    @endif
</table>

@if ($lockUrl)
<div class="callout callout-red">
    <div class="callout-title">This wasn't me</div>
    If you did not do this, lock your signing now. Nothing can be signed with your name until you unlock it in the Student Portal after verifying it is you.
</div>

<x-email.button :href="$lockUrl" variant="danger">This wasn't me — lock my signing</x-email.button>
<p class="muted" style="font-size:12px;">The link works for 7 days. Then also tell your adviser or the ICT Unit.</p>
@endif
@endsection
