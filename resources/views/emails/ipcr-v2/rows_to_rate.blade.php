@extends('emails.layouts.base')

@section('header-title', 'IPCR V2 Rating')
@section('header-subtitle', 'Individual Performance Commitment and Review — V2')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">{{ $headline }}</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Employee</td><td class="val">{{ $ipcr->user?->name ?? '—' }}</td></tr>
    <tr><td class="lbl">Rating Period</td><td class="val">{{ $ipcr->period?->label ?? '—' }}</td></tr>
</table>

<p class="lead"><a href="{{ $url }}">Open it in the system</a>.</p>
@endsection
