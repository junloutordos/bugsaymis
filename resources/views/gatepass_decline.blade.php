@extends('layouts.action-result')

@section('page-title')Decline Gate Pass
@endsection
@section('status', 'warning')
@section('eyebrow', 'Gate Pass')
@section('title')Decline Gate Pass #{{ $gatepass->id }}@endsection

@section('content')
<p class="lead">Please give a reason for declining. The requester will be notified.</p>

@isset($details)
    @include('gatepass._details', ['details' => $details])
@endisset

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
