@extends('layouts.action-result')

@section('page-title', 'Decline Purchase Request')
@section('status', 'warning')
@section('eyebrow', 'Procurement')
@section('title', 'Decline Purchase Request')

@section('content')
<p class="lead">Give a reason for declining the purchase request. The requester will be notified.</p>
<dl class="details">
    <div><dt>Request ID</dt><dd class="mono">{{ $procurement->id }}</dd></div>
</dl>

<form method="POST" action="{{ $postAction }}">
    @csrf
    <label for="reason">Reason <span class="hint" style="display:inline;font-weight:400;">(optional)</span></label>
    <textarea id="reason" name="reason"></textarea>

    <div class="actions">
        <button type="submit" class="btn btn-danger">Submit decline</button>
    </div>
</form>
@endsection
