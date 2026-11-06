@extends('layouts.action-result')

@section('page-title')Review Gate Pass
@endsection
@section('status', 'info')
@section('eyebrow', 'Gate Pass')
@section('title')Review Gate Pass {{ $details['controlno'] ?? '#'.$gatepass->id }}@endsection

@section('content')
<p class="lead">Check the details below. The gate pass is only approved when you press Approve.</p>

@include('gatepass._details', ['details' => $details])

<form method="post" action="{{ $postAction }}">
    @csrf
    <div class="actions">
        <button type="submit" class="btn btn-primary">Approve gate pass</button>
        <a class="btn btn-danger" href="{{ $declineUrl }}">Decline…</a>
    </div>
</form>
@endsection

@section('note', 'Approving records your digital signature on the gate pass and notifies the employee.')
