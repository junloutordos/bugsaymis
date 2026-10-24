@extends('layouts.action-result')

@section('page-title', 'Already Decided')
@section('status', 'info')
@section('eyebrow', 'Gate Pass')
@section('title', 'Already Decided')

@section('content')
<p class="lead">This cancellation request has already been decided or withdrawn.</p>
<dl class="details">
    <div><dt>Gate Pass ID</dt><dd class="mono">{{ $gatepass->id }}</dd></div>
</dl>
@if(!empty($reason))
<div class="reason"><span class="reason-label">Reason</span>{{ $reason }}</div>
@endif
@endsection

@section('actions')
<a class="btn btn-primary" href="{{ url('/') }}">Return to Atlas</a>
@endsection
