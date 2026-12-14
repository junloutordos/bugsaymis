@extends('emails.layouts.base')

@section('header-title', 'Your Hazard Pay for '.$month)
@section('header-subtitle', 'Hazard Pay')
@section('preheader', 'Please review your computation before it is finalized.')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName }}</strong>,</p>

<p class="lead">Your hazard pay computation for <strong>{{ $month }}</strong> is ready. Please review it and either confirm it or tell us what looks wrong before it goes to the Hazard Allowance Committee.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">{{ $advance ? 'Exposure (projected to month end)' : 'Actual exposure' }}</td><td class="val">{{ $days }} of {{ $workingDays }} working days</td></tr>
    <tr><td class="lbl">Rate of hazard allowance</td><td class="val">{{ $rate }}%</td></tr>
    <tr><td class="lbl">Risk level</td><td class="val">{{ $riskLevel }}</td></tr>
    @if($deadline)
    <tr><td class="lbl">Please respond by</td><td class="val">{{ $deadline }}</td></tr>
    @endif
</table>
@endsection

@section('actions')
<x-email.button href="{{ $viewUrl }}">Review my statement</x-email.button>
@endsection
