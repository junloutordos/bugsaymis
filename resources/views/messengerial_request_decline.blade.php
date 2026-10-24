@extends('layouts.action-result')

@section('page-title')Decline Messengerial Request
@endsection
@section('status', 'warning')
@section('eyebrow', 'Messengerial Request')
@section('title')Decline Messengerial Request #{{ $messengerialRequest->id }}@endsection

@section('content')
<p class="lead">Please give a reason for declining. The requester will be notified.</p>

<form method="post" action="{{ $postAction }}">
    @csrf
    <label for="reason">Reason <span class="req" aria-hidden="true">*</span></label>
    <textarea id="reason" name="reason" required aria-required="true">{{ old('reason') }}</textarea>
    @error('reason')<p class="errors" role="alert">{{ $message }}</p>@enderror

    <div class="actions">
        <button type="submit" class="btn btn-danger">Submit decline</button>
        <a class="btn btn-secondary" href="javascript:window.close()">Close</a>
    </div>
</form>
@endsection
