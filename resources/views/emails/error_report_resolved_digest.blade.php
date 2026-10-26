@extends('emails.layouts.base')

@section('header-title','Error Reports — Resolved')
@section('header-subtitle','Error Reporting')

@section('content')
<p class="greeting">Hello <strong>{{ $reporter->name }}</strong>,</p>
<p class="lead">
    @if($reports->count() === 1)
        An error report you filed has been <strong>resolved</strong>. You were not notified when this happened, so here is the update.
    @else
        {{ $reports->count() }} error reports you filed have been <strong>resolved</strong>. You were not notified when this happened, so here are the updates.
    @endif
</p>

@foreach($reports as $r)
<table class="details" role="presentation">
    <tr><td class="lbl">Report No.</td><td class="val"><strong style="font-family:monospace;">{{ $r->report_no }}</strong></td></tr>
    <tr><td class="lbl">Title</td><td class="val"><strong>{{ $r->title }}</strong></td></tr>
    <tr><td class="lbl">Resolved</td><td class="val">{{ $r->resolved_at ? $r->resolved_at->setTimezone('Asia/Manila')->format('F j, Y') : '—' }}</td></tr>
    @if(filled($r->action_taken))
    <tr><td class="lbl">MIS note</td><td class="val">{!! nl2br(e($r->action_taken)) !!}</td></tr>
    @endif
</table>
@endforeach

<p class="lead">If a problem is still happening, please file a new report and mention its report number.</p>
@endsection

@section('actions')
<x-email.button href="{{ route('error-reports.my') }}">View My Error Reports</x-email.button>
@endsection
