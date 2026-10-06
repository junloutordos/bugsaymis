@extends('emails.layouts.base')

@section('header-title')Evaluation Conference@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">A post-evaluation conference has been scheduled for the student evaluation of teaching performance — <strong>{{ $conference->period->name }}</strong>.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Teacher</td><td class="val">{{ $teacher->name }}</td></tr>
    <tr><td class="lbl">When</td><td class="val">{{ $when }}</td></tr>
    @if($conference->venue)
    <tr><td class="lbl">Where</td><td class="val">{{ $conference->venue }}</td></tr>
    @endif
</table>

<div class="callout callout-blue">
    <div class="callout-title">What to expect</div>
    The CID Chief, the Academic Unit Head and the teacher discuss the student feedback, strengths and areas for growth.
    An improvement plan follows in Atlas.
</div>
@endsection
