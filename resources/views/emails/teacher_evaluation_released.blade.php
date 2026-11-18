@extends('emails.layouts.base')

@section('header-title')Teaching Performance Evaluation
@endsection
@section('header-subtitle', 'Teacher Evaluation')

@section('content')
<p class="greeting">Dear <strong>{{ $teacher->name }}</strong>,</p>
<p class="lead">
    The results of the student evaluation of your teaching performance for <strong>{{ $period->name }}</strong> have been released by the Curriculum and Instruction Division.
    @if ($version > 1) This is an <strong>updated</strong> release (version {{ $version }}). @endif
    A copy is attached as a PDF.
</p>

@if (($summary['overall'] ?? null) !== null)
<div class="amount-box">
    <p class="amount-label">Your overall mean</p>
    <p class="amount-value">{{ number_format((float) $summary['overall'], 2) }}</p>
    @if (!empty($summary['subjects']))
        <p class="amount-note">{{ implode(' · ', $summary['subjects']) }}</p>
    @endif
</div>
@endif

<table class="details" role="presentation">
    <tr><td class="lbl">Evaluation period</td><td class="val">{{ $period->name }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $version }}</td></tr>
    @if (!empty($summary['signed_by']))
    <tr><td class="lbl">Signed by</td><td class="val">{{ $summary['signed_by'] }}@if (!empty($summary['signed_at'])) · {{ $summary['signed_at'] }}@endif</td></tr>
    @endif
</table>

<x-email.button :href="$url">View in Atlas</x-email.button>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    This document is for you, your Academic Unit Head and the CID only. Your Academic Unit Head also receives your unit's summary. Student responses are anonymous.
</div>
@endsection
