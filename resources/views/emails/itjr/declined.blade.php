@extends('layouts.action-result')

@section('page-title', 'Request Declined')
@section('status', 'danger')
@section('eyebrow', 'IT Job Request')
@section('title', 'Request Declined')

@section('content')
<p class="lead">The following IT Job Request has been declined. The requestor has been notified.</p>
<dl class="details">
    <div><dt>ITJR No.</dt><dd class="mono">{{ $jobRequest->itjr_no }}</dd></div>
    <div><dt>Title</dt><dd>{{ $jobRequest->title }}</dd></div>
    <div><dt>Status</dt><dd><span class="badge">{{ $jobRequest->status }}</span></dd></div>
</dl>
@if(!empty($reason))
<div class="reason"><span class="reason-label">Reason for decline</span>{{ $reason }}</div>
@endif
@endsection

@section('note', 'You may close this window.')
