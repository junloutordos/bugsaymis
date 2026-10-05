@extends('emails.layouts.base')

@section('header-title')Request Declined@endsection
@section('header-subtitle','Certificate of Appearance — PSHS-CRC')

@section('content')
<p class="greeting">Dear <strong>{{ $visit->requester?->name }}</strong>,</p>
<p class="lead">Your request for a Certificate of Appearance was declined by the Office of the Campus Director.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Purpose</td><td class="val">{{ $visit->purpose }}</td></tr>
    <tr><td class="lbl">Date of Appearance</td><td class="val">{{ $visit->date_from?->format('F j, Y') }}</td></tr>
    <tr><td class="lbl">Visitors</td><td class="val">{{ $visit->certificates->pluck('visitor_name')->implode(', ') }}</td></tr>
</table>

<div class="callout callout-blue">
    <div class="callout-title">Reason</div>
    {{ $visit->decision_remarks }}
</div>
@endsection
