@extends('emails.layouts.base')

@section('header-title', $outcome === 'approved' ? 'Gate Pass Cancelled' : 'Cancellation Request Declined')
@section('header-subtitle','Atlas — Gate Pass System')

@section('content')
<p class="greeting">Hello <strong>{{ $gatepass->name ?? ($gatepass->employee_name ?? 'Requester') }}</strong>,</p>
@if($outcome === 'approved')
<p class="lead">Your gate pass cancellation request has been <strong>approved</strong>. The gate pass is now cancelled.</p>
@else
<p class="lead">Your gate pass cancellation request has been <strong>declined</strong>. The gate pass remains in effect.</p>
@endif

<table class="details" role="presentation">
    <tr><td class="lbl">Control No.</td><td class="val"><strong>{{ $gatepass->controlno ?? '—' }}</strong></td></tr>
    <tr><td class="lbl">Date</td><td class="val">{{ $gatepass->gatepass_date ?? '—' }}</td></tr>
    <tr><td class="lbl">Destination</td><td class="val">{{ $gatepass->destination ?? '—' }}</td></tr>
</table>

@if(!empty($gatepass->cancellation_decision_remarks))
<div class="callout {{ $outcome === 'approved' ? 'callout-green' : 'callout-red' }}">
    <div class="callout-title">Remarks</div>
    {{ $gatepass->cancellation_decision_remarks }}
</div>
@endif
@endsection
