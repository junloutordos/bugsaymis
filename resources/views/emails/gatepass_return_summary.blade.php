@extends('emails.layouts.base')

@section('header-title')Gate pass returns — {{ $month }}@endsection
@section('header-subtitle','Gate Pass System')

@section('content')
<p class="greeting">Hello <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">Here is where {{ $month }} stands.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Unreturned passes</td><td class="val"><strong>{{ $stats['passes'] }}</strong></td></tr>
    <tr><td class="lbl">Employees</td><td class="val">{{ $stats['employees'] }}</td></tr>
    <tr><td class="lbl">Over 7 working days</td><td class="val">{{ $stats['over_seven'] }}</td></tr>
    <tr><td class="lbl">Return rate</td><td class="val">{{ $stats['return_rate'] === null ? '—' : $stats['return_rate'].'%' }}</td></tr>
</table>
@endsection

@section('actions')
<x-email.button href="{{ $url }}">Open Gate Pass Returns</x-email.button>
@endsection
