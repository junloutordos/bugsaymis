@extends('emails.layouts.base')

@section('header-title','Gate Pass Cancellation — Approval Needed')
@section('header-subtitle','Gate Pass System')
@section('preheader', 'A gate pass cancellation is waiting for your decision.')

@section('content')
<p class="greeting">Hello <strong>Division Chief</strong>,</p>
<p class="lead">{{ $requester->name ?? 'An employee' }} has requested to <strong>cancel</strong> a gate pass. Please act within <strong>24 hours</strong>. Nothing changes on the original gate pass until you decide.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Control No.</td><td class="val"><strong>{{ $gatepass->controlno ?? '—' }}</strong></td></tr>
    <tr><td class="lbl">Requestor</td><td class="val">{{ $requester->name ?? '—' }}</td></tr>
    <tr><td class="lbl">Gate Pass Type</td><td class="val">{{ $gatepass->gatepass_type ?? '—' }}</td></tr>
    <tr><td class="lbl">Date</td><td class="val">{{ $gatepass->gatepass_date ?? '—' }}</td></tr>
    <tr><td class="lbl">Current Status</td><td class="val">{{ $gatepass->status ?? '—' }}</td></tr>
    <tr><td class="lbl">Destination</td><td class="val">{{ $gatepass->destination ?? '—' }}</td></tr>
</table>

@if(!empty($gatepass->cancellation_reason))
<div class="callout callout-amber">
    <div class="callout-title">Reason for Cancellation Request</div>
    {{ $gatepass->cancellation_reason }}
</div>
@endif
@endsection

@section('actions')
<x-email.button href="{{ $approveUrl }}">Approve Cancellation</x-email.button>
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('fallback-links')
<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>
@if(!empty($declineUrl))<p>Decline: <a href="{{ $declineUrl }}">{{ $declineUrl }}</a></p>@endif
@endsection

@section('footer-note')If you do not have permission to decide this request, you may ignore this email.@endsection
