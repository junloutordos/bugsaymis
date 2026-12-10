@extends('layouts.action-result')

@section('page-title', 'Decline IT Job Request')
@section('status', 'warning')
@section('eyebrow', 'IT Job Request')
@section('title', 'Decline IT Job Request')

@section('content')
<p class="lead">You are declining the following IT Job Request as OCD. Please give a reason so the requestor and Division Chief are informed.</p>
<dl class="details">
    <div><dt>ITJR No.</dt><dd class="mono">{{ $jobRequest->itjr_no }}</dd></div>
    <div><dt>Title</dt><dd>{{ $jobRequest->title }}</dd></div>
    <div><dt>Submitted By</dt><dd>{{ $jobRequest->user?->name ?? '—' }}</dd></div>
    <div><dt>DC Approved</dt><dd>{{ $jobRequest->dc_approval_date ? \Carbon\Carbon::parse($jobRequest->dc_approval_date)->format('F j, Y') : '—' }}</dd></div>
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
