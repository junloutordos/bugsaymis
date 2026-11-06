@extends('emails.layouts.base')

@section('header-title')Gate Pass — {{ $status }}@endsection
@section('header-subtitle','Gate Pass System')

@section('content')
@if($forApprover)
<p class="greeting">Hello <strong>{{ $recipientName ?? 'Approver' }}</strong>,</p>
<p class="lead">This gate pass was approved by the Division Chief and now needs the approval of the Office of the Campus Director.</p>

@include('emails.partials.gatepass_details', ['g' => $g])
@else
<p class="greeting">Hello <strong>{{ $gatepass->name ?? 'Requestor' }}</strong>,</p>
<p class="lead">Your gate pass status has been updated.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Control No.</td><td class="val"><strong>{{ $g['controlno'] ?? $gatepass->id }}</strong></td></tr>
    <tr><td class="lbl">Gate Pass Date</td><td class="val"><strong>{{ $g['date_label'] ?? '—' }}</strong></td></tr>
    <tr><td class="lbl">Time Out / In</td><td class="val">{{ $g['time_range'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Destination</td><td class="val">{{ $g['destination'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Purpose</td><td class="val">{{ $g['purpose'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Date Filed</td><td class="val">{{ $g['filed_label'] ?? '—' }}</td></tr>
    <tr><td class="lbl">Status</td><td class="val"><span class="badge {{ str_contains(strtolower($status ?? ''), 'approved') ? 'badge-green' : 'badge-red' }}">{{ $status }}</span></td></tr>
    @if(!empty($actor))<tr><td class="lbl">Actioned By</td><td class="val">{{ $actor }}</td></tr>@endif
    @if(!empty($reason))<tr><td class="lbl">Reason</td><td class="val" style="color:#991b1b;">{{ $reason }}</td></tr>@endif
</table>
@endif
@endsection

@section('actions')
@if(!empty($approveUrl) || !empty($declineUrl))
    @if(!empty($approveUrl))<x-email.button href="{{ $approveUrl }}">Review &amp; Approve</x-email.button>@endif
    @if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endif
@endsection

@section('fallback-links')
@if(!empty($approveUrl))<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>@endif
@if(!empty($declineUrl))<p>Decline: <a href="{{ $declineUrl }}">{{ $declineUrl }}</a></p>@endif
@endsection
