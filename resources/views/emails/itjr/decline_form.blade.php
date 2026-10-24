@extends('layouts.action-result')

@section('page-title', 'Decline IT Job Request')
@section('status', 'warning')
@section('eyebrow', 'IT Job Request')
@section('title', 'Decline IT Job Request')

@section('content')
<p class="lead">You are declining the following IT Job Request as Division Chief. Please give a reason so the requestor is informed.</p>
<dl class="details">
    <div><dt>ITJR No.</dt><dd class="mono">{{ $jobRequest->itjr_no }}</dd></div>
    <div><dt>Title</dt><dd>{{ $jobRequest->title }}</dd></div>
    <div><dt>Submitted By</dt><dd>{{ $jobRequest->user?->name ?? '—' }}</dd></div>
</dl>

<form method="POST" action="{{ $postAction }}">
    @csrf
    <label for="reason">Reason for decline <span class="req" aria-hidden="true">*</span></label>
    <textarea name="reason" id="reason" rows="4" required aria-required="true" placeholder="Explain why this request is being declined"></textarea>
    @error('reason')<p class="errors" role="alert">{{ $message }}</p>@enderror

    <div class="actions">
        <button type="submit" class="btn btn-danger">Submit decline</button>
    </div>
</form>
@endsection
