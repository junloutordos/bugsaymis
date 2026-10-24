@extends('layouts.action-result')

@section('page-title', 'Already Processed')
@section('status', 'info')
@section('eyebrow', 'IT Job Request')
@section('title', 'Already Processed')

@section('content')
<p class="lead">This IT Job Request has already been processed. No further action is needed from you.</p>
<dl class="details">
    <div><dt>ITJR No.</dt><dd class="mono">{{ $jobRequest->itjr_no }}</dd></div>
    <div><dt>Current Status</dt><dd><span class="badge">{{ $jobRequest->status }}</span></dd></div>
</dl>
@endsection

@section('note', 'You may close this window.')
