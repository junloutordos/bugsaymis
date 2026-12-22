@extends('emails.layouts.base')

@section('header-title', 'IPCR V2 Status Update')
@section('header-subtitle', 'Individual Performance Commitment and Review — V2')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">The IPCR V2 for <strong>{{ $ipcr->user->name }}</strong> is now <strong>{{ $newStatus }}</strong>.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Rating Period</td><td class="val">{{ $ipcr->period?->label ?? '—' }}</td></tr>
    <tr><td class="lbl">Status</td><td class="val"><span class="badge badge-blue">{{ $newStatus }}</span></td></tr>
    <tr><td class="lbl">Date</td><td class="val">{{ now()->format('F j, Y, g:i A') }}</td></tr>
</table>

@if($newStatus === 'Approved by PMT' && $recipient->hasRole('OCD'))
<p class="lead">This IPCR is waiting for your signature as Campus Director. <a href="{{ route('pmt-ipcr-v2.show', $ipcr->id) }}">Open it to sign</a>.</p>
@endif

@if(!empty($remarks))
<div class="callout callout-amber">
    <div class="callout-title">{{ $remarksTitle }}</div>
    {{ $remarks }}
</div>
@endif
@endsection
