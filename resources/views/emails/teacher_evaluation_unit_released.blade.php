@extends('emails.layouts.base')

@section('header-title')Unit Evaluation Results
@endsection
@section('header-subtitle', 'Teacher Evaluation')

@section('content')
<p class="greeting">Dear <strong>{{ $head->name }}</strong>,</p>
<p class="lead">
    @if ($version > 1)
        The results for <strong>{{ $period->name }}</strong> have been <strong>updated</strong> (version {{ $version }}).
    @else
        The Curriculum and Instruction Division has released the results of the student evaluation of teaching performance for <strong>{{ $period->name }}</strong>.
    @endif
    The consolidated summary for {{ count($stats['unit_names']) > 1 ? 'your units' : 'your unit' }} is attached as a PDF.
</p>

<div class="amount-box">
    <p class="amount-label">Unit mean</p>
    <p class="amount-value">{{ $stats['mean'] !== null ? number_format($stats['mean'], 2) : '—' }}</p>
    <p class="amount-note">
        {{ $stats['teachers'] }} {{ \Illuminate\Support\Str::plural('teacher', $stats['teachers']) }}
        · {{ $stats['results'] }} {{ \Illuminate\Support\Str::plural('result', $stats['results']) }} released
        @if ($stats['below_threshold'] > 0)
            · <strong>{{ $stats['below_threshold'] }} below {{ number_format((float) config('teacher_evaluation.low_rating_threshold'), 2) }}</strong>
        @endif
    </p>
</div>

<table class="details" role="presentation">
    <tr><td class="lbl">{{ count($stats['unit_names']) > 1 ? 'Units' : 'Unit' }}</td><td class="val">{{ implode(', ', $stats['unit_names']) }}</td></tr>
    <tr><td class="lbl">Evaluation period</td><td class="val">{{ $period->name }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $version }}</td></tr>
    @if (!empty($stats['signed_by']))
    <tr><td class="lbl">Signed by</td><td class="val">{{ $stats['signed_by'] }}@if (!empty($stats['signed_at'])) · {{ $stats['signed_at'] }}@endif</td></tr>
    @endif
</table>

<x-email.button :href="$url">{{ str_contains($url, '/cid/') ? 'Open Evaluation Results' : 'Open Unit Results' }}</x-email.button>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    This summary is for you and the CID only. Student comments are not included in the attachment — open Unit Results in Atlas to see them. Student responses are anonymous.
</div>
@endsection
