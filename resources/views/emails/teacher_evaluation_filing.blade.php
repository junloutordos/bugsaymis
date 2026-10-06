@extends('emails.layouts.base')

@section('header-title')Records Filing — {{ $filing->file_code }}@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear Human Resource Management Unit,</p>
<p class="lead">The Curriculum and Instruction Division has filed the records of the student evaluation of teaching performance — <strong>{{ $period->name }}</strong> — under file code <strong>{{ $filing->file_code }}</strong>. Your copy is attached as a PDF.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">File code</td><td class="val">{{ $filing->file_code }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $filing->version }}</td></tr>
    <tr><td class="lbl">Filed</td><td class="val">{{ $filing->filed_at->format('F j, Y') }}</td></tr>
</table>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    The packet contains the consolidated results, conference records and approved improvement plans. Conference discussion notes are not included.
</div>
@endsection
