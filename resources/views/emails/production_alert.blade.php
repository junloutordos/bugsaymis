@extends('emails.layouts.base')

@section('header-title','Production Alert')
@section('header-subtitle','System Monitoring')

@section('content')
<p class="greeting">Hello <strong>MIS Team</strong>,</p>
<p class="lead">The system recorded the following since the last check. The same problem is not repeated for 24 hours. Full messages are in the server logs, not in this email.</p>

@foreach($errors as $error)
<table class="details" role="presentation">
    <tr><td class="lbl">{{ $error['new'] ? 'New error' : 'Repeating error' }}</td><td class="val"><strong>{{ $error['class'] }}</strong></td></tr>
    <tr><td class="lbl">Page</td><td class="val">{{ $error['page'] }}</td></tr>
    @if($error['where'])
    <tr><td class="lbl">Code</td><td class="val" style="font-family:monospace;font-size:12px;">{{ $error['where'] }}</td></tr>
    @endif
    <tr><td class="lbl">Times / users</td><td class="val">{{ $error['count'] }} / {{ $error['users'] }}</td></tr>
    <tr><td class="lbl">Reference</td><td class="val" style="font-family:monospace;">{{ $error['reference'] }}</td></tr>
</table>
@endforeach

@foreach($jobs as $job)
<table class="details" role="presentation">
    <tr><td class="lbl">Failed job</td><td class="val"><strong>{{ $job['job'] }}</strong> ({{ $job['count'] }})</td></tr>
    <tr><td class="lbl">Error</td><td class="val">{{ $job['class'] }}</td></tr>
</table>
@endforeach
@endsection

@section('actions')
<x-email.button href="{{ route('error-reports.index') }}">Open Error Reports</x-email.button>
@endsection
