@extends('emails.layouts.base')

@section('header-title')Request Approved@endsection
@section('header-subtitle','Certificate of Appearance — PSHS-CRC')

@section('content')
<p class="greeting">Dear <strong>{{ $visit->requester?->name }}</strong>,</p>
<p class="lead">Your Certificate of Appearance request was approved and signed by the Campus Director. Each visitor has been emailed their own certificate, and a copy of every certificate is attached here.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Purpose</td><td class="val">{{ $visit->purpose }}</td></tr>
    <tr><td class="lbl">Date of Appearance</td><td class="val">{{ $visit->date_from?->format('F j, Y') }}</td></tr>
    @foreach($visit->certificates as $cert)
    <tr>
        <td class="lbl">{{ $cert->visitor_name }}</td>
        <td class="val"><strong style="font-family:monospace;">{{ $cert->control_number }}</strong> &middot; {{ $cert->email }}</td>
    </tr>
    @endforeach
</table>

<p class="lead">You can also download the certificates anytime under Administration &rarr; My COA Requests.</p>
@endsection
