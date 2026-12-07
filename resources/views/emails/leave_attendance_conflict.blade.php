@php
    $dateList = collect($dates)->map(fn ($d) => \Carbon\Carbon::parse($d)->format('F j, Y'))->implode(', ');
    $isCancelled = $kind === 'cancelled';
@endphp
@extends('emails.layouts.base')

@section('header-title', $isCancelled ? 'Leave Dates Cancelled' : 'DTR Punches on a Leave Date')
@section('header-subtitle', 'Leave Application')
@section('preheader', $isCancelled ? 'HR cancelled leave dates on ' . $leave->control_no . '.' : 'There are DTR punches on approved leave dates for ' . $leave->control_no . '.')

@section('content')
<p class="greeting">Hello,</p>
@if($isCancelled)
<p class="lead">
    HR cancelled the dates below on your leave application because you reported for work on those days.
    The leave credits for them have been returned to your balance.
</p>
@elseif($kind === 'chief')
<p class="lead">
    {{ $employee->name }} has DTR punches on dates covered by an approved leave. HR will confirm whether the leave stands
    or those dates are cancelled. This is for your information.
</p>
@else
<p class="lead">
    Your DTR shows time punches on dates covered by your approved leave. If you did not take the leave on those days,
    request cancellation of those dates so your leave credits are returned. If you did take the leave, you do not need to do anything.
</p>
@endif

<table class="details" role="presentation">
    <tr><td class="lbl">Reference No.</td><td class="val"><strong>{{ $leave->control_no }}</strong></td></tr>
    <tr><td class="lbl">Employee</td><td class="val">{{ $employee->name }}</td></tr>
    <tr><td class="lbl">Leave Type</td><td class="val">{{ $leave->leaveType?->name ?? '—' }}</td></tr>
    <tr><td class="lbl">{{ $isCancelled ? 'Cancelled Dates' : 'Dates With Punches' }}</td><td class="val">{{ $dateList }}</td></tr>
</table>

@unless($isCancelled)
<div class="callout callout-amber">
    <div class="callout-title">Nothing is cancelled automatically</div>
    The leave and its credits stay as they are until HR or you act on it.
</div>
@endunless
@endsection

@section('actions')
<x-email.button href="{{ $url }}">{{ $kind === 'employee' ? 'Open Leave Application' : 'View Leave Application' }}</x-email.button>
@endsection

@section('fallback-links')
<p>Leave application: <a href="{{ $url }}">{{ $url }}</a></p>
@endsection

@section('footer-note')You will need to sign in to Atlas to open it.@endsection
