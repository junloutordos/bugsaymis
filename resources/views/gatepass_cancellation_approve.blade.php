@extends('layouts.action-result')

@section('page-title')Approve Cancellation
@endsection
@section('status', 'warning')
@section('eyebrow', 'Gate Pass')
@section('title')Approve Cancellation of Gate Pass #{{ $gatepass->id }}@endsection

@section('content')
<p class="lead">Please add your remarks. The gate pass will be cancelled and the requester will be notified.</p>

<form method="post" action="{{ $postAction }}">
    @csrf
    <label for="remarks">Remarks <span class="req" aria-hidden="true">*</span></label>
    <textarea id="remarks" name="remarks" required minlength="10" aria-required="true">{{ old('remarks') }}</textarea>
    @error('remarks')<p class="errors" role="alert">{{ $message }}</p>@enderror

    <div class="actions">
        <button type="submit" class="btn btn-primary">Approve cancellation</button>
        <a class="btn btn-secondary" href="javascript:window.close()">Close</a>
    </div>
</form>
@endsection
