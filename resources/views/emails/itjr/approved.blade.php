@extends('layouts.action-result')

@section('page-title', 'Action Recorded')
@section('status', 'success')
@section('eyebrow', 'IT Job Request')
@section('title', 'Action Recorded')

@section('content')
<p class="lead">Your approval has been recorded. The request will proceed to the next step.</p>
<dl class="details">
    <div><dt>ITJR No.</dt><dd class="mono">{{ $jobRequest->itjr_no }}</dd></div>
    <div><dt>Title</dt><dd>{{ $jobRequest->title }}</dd></div>
    <div><dt>Submitted By</dt><dd>{{ $jobRequest->user?->name ?? '—' }}</dd></div>
    <div><dt>Status</dt><dd><span class="badge">{{ $jobRequest->status }}</span></dd></div>
</dl>
@endsection

@section('note', 'You may close this window.')
