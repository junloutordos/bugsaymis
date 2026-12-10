@extends('emails.layouts.base')

@section('header-title', $label . ' Cancellation Requested')
@section('header-subtitle', 'Approvals')
@section('preheader', ($requester->name ?? 'An employee') . ' asked to cancel ' . $controlNo . '.')

@section('content')
<p class="greeting">Hello,</p>
<p class="lead">
    {{ $requester->name ?? 'An employee' }} has requested to <strong>cancel</strong> {{ $label === 'Leave Application' ? 'a leave application' : 'a gate pass' }}.
    @if($audience === 'chief')
        As their Division Chief, you can approve or decline it. Nothing changes on the original record until you decide.
    @elseif($audience === 'ocd')
        This {{ $label === 'Leave Application' ? 'leave' : 'gate pass' }} went through your office, so you can approve or decline the cancellation. Nothing changes on the original record until you decide.
    @elseif($audience === 'admin')
        There is no Division Chief who can decide this request, so it needs an Administrator.
    @else
        The Division Chief decides this request. You can also cancel it right away from the Approvals Inbox if it needs to be done now.
    @endif
</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Reference No.</td><td class="val"><strong>{{ $controlNo }}</strong></td></tr>
    <tr><td class="lbl">Requestor</td><td class="val">{{ $requester->name ?? '—' }}</td></tr>
    @foreach($details as $detailLabel => $detailValue)
        <tr><td class="lbl">{{ $detailLabel }}</td><td class="val">{{ $detailValue }}</td></tr>
    @endforeach
</table>

@if(!empty($reason))
<div class="callout callout-amber">
    <div class="callout-title">Reason for Cancellation Request</div>
    {{ $reason }}
</div>
@endif
@endsection

@section('actions')
<x-email.button href="{{ $inboxUrl }}">Open Approvals Inbox</x-email.button>
@endsection

@section('fallback-links')
<p>Approvals Inbox: <a href="{{ $inboxUrl }}">{{ $inboxUrl }}</a></p>
@endsection

@section('footer-note')You are receiving this because you can act on cancellation requests. You will need to sign in to Atlas to open it.@endsection
