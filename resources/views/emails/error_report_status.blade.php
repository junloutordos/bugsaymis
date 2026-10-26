@extends('emails.layouts.base')

@section('header-title')Error Report — {{ $report->statusLabel() }}@endsection
@section('header-subtitle','Error Reporting')

@section('content')
<p class="greeting">Hello <strong>{{ $report->reporter?->name ?? 'there' }}</strong>,</p>
<p class="lead">
    @if($event === 'submitted')
        Thank you for reporting this. We received your error report and the MIS team will look into it.
    @elseif($event === 'in_progress')
        The MIS team has started working on your error report.
    @elseif($event === 'resolved')
        Your error report has been <strong>resolved</strong>.
    @elseif($event === 'reopened')
        Your error report was <strong>reopened</strong> and is being looked at again.
    @else
        The MIS team added an update to your error report.
    @endif
</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Report No.</td><td class="val"><strong style="font-family:monospace;">{{ $report->report_no }}</strong></td></tr>
    <tr><td class="lbl">Title</td><td class="val"><strong>{{ $report->title }}</strong></td></tr>
    <tr><td class="lbl">Filed</td><td class="val">{{ $report->created_at->setTimezone('Asia/Manila')->format('F j, Y, g:i A') }} PHT</td></tr>
    <tr><td class="lbl">Status</td><td class="val"><span class="badge {{ $report->status === 'resolved' ? 'badge-green' : ($report->status === 'in_progress' ? 'badge-blue' : 'badge-red') }}">{{ $report->statusLabel() }}</span></td></tr>
    @if($report->status === 'resolved' && $report->resolved_at)
    <tr><td class="lbl">Resolved</td><td class="val">{{ $report->resolved_at->setTimezone('Asia/Manila')->format('F j, Y, g:i A') }} PHT</td></tr>
    @endif
</table>

@if(filled($report->action_taken))
<div class="callout callout-blue">
    <div class="callout-title">Note from the MIS team</div>
    {!! nl2br(e($report->action_taken)) !!}
</div>
@endif

@if($event === 'resolved')
<p class="lead">If the problem is still happening, please file a new report and mention {{ $report->report_no }}.</p>
@endif
@endsection

@section('actions')
<x-email.button href="{{ route('error-reports.my') }}">View My Error Reports</x-email.button>
@endsection
