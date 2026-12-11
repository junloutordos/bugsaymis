@extends('emails.layouts.base')

@section('header-title')Gate pass not yet returned @endsection
@section('header-subtitle','Gate Pass System')

@section('content')
<p class="greeting">Hello <strong>{{ $employee->name }}</strong>,</p>
<p class="lead">HR has not received the following approved gate pass{{ count($passes) === 1 ? '' : 'es' }}. Please return the signed slip to HR so the actual time out can be recorded. Your DTR for the period may be held until then.</p>

@foreach($passes as $pass)
<table class="details" role="presentation">
    <tr><td class="lbl">Control No.</td><td class="val"><strong>{{ $pass['controlno'] }}</strong></td></tr>
    <tr><td class="lbl">Date</td><td class="val">{{ \Carbon\Carbon::parse($pass['date'])->format('F j, Y') }}</td></tr>
    <tr><td class="lbl">Type</td><td class="val">{{ $pass['type'] ?: '—' }}</td></tr>
    <tr><td class="lbl">Destination</td><td class="val">{{ $pass['destination'] ?: '—' }}</td></tr>
</table>
@endforeach

<p class="lead">If you did not use a pass, or the slip was lost, tell HR so they can settle it.</p>
@endsection

@section('actions')
<x-email.button href="{{ route('gatepass.index') }}">Open my gate passes</x-email.button>
@endsection
