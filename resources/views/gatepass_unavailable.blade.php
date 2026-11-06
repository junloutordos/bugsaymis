@extends('layouts.action-result')

@section('page-title')Gate Pass Not Awaiting Approval
@endsection
@section('status', 'info')
@section('eyebrow', 'Gate Pass')
@section('title', 'Nothing to approve here')

@section('content')
<p class="lead">
    This gate pass is currently <strong>{{ $gatepass->status }}</strong>, so it is not waiting for the Office of the Campus Director.
</p>

@include('gatepass._details', ['details' => $details])
@endsection

@section('actions')
<a class="btn btn-primary" href="{{ url('/') }}">Return to Atlas</a>
@endsection
