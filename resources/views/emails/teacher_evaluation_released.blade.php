@extends('emails.layouts.base')

@section('header-title')Teaching Performance Evaluation@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $teacher->name }}</strong>,</p>
<p class="lead">The results of the student evaluation of your teaching performance for <strong>{{ $period->name }}</strong> have been released by the Curriculum and Instruction Division. A copy is attached to this email as a PDF.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Evaluation period</td><td class="val">{{ $period->name }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $version }}</td></tr>
</table>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    This document is for you, your Academic Unit Head and the CID only. Student responses are anonymous.
    You can also view your results in Atlas under <strong>My Evaluations</strong>:
    <a href="{{ $url }}">{{ $url }}</a>
</div>
@endsection
