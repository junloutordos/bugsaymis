@extends('emails.layouts.base')

@section('header-title', 'IPCR Function Request')
@section('header-subtitle', 'Individual Performance Commitment and Review — V2')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">{{ $headline }}</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Employee</td><td class="val">{{ $functionRequest->employee?->name ?? '—' }}</td></tr>
    <tr><td class="lbl">Request</td><td class="val">{{ $functionRequest->action === 'add' ? 'Add' : 'Remove' }} a {{ $functionRequest->function_type }} function</td></tr>
    <tr><td class="lbl">Function</td><td class="val">{{ $functionRequest->label }}</td></tr>
    <tr><td class="lbl">Status</td><td class="val"><span class="badge badge-blue">{{ ucfirst($functionRequest->status) }}</span></td></tr>
</table>

@if(!empty($remarks))
<div class="callout callout-amber">
    <div class="callout-title">{{ $functionRequest->status === 'declined' ? 'Reason' : 'Why it was asked' }}</div>
    {{ $remarks }}
</div>
@endif
@endsection
