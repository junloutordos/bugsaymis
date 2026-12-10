@extends('emails.layouts.base')

@section('header-title', 'Waiting for your approval')
@section('header-subtitle', $tabLabel)
@section('preheader', $item['requester_name'] . ' · ' . $item['summary'])

@section('content')
<p class="greeting">Hello <strong>{{ $approver->name }}</strong>,</p>
@if(!empty($item['delegated_for']))
<p class="lead">A request is waiting for you in the Approvals Inbox. You are acting for <strong>{{ $item['delegated_for']['name'] }}</strong> under {{ $item['delegated_for']['so_number'] }}. You approve as yourself, with your own PIN.</p>
@else
<p class="lead">A request is waiting for your action in the Approvals Inbox.</p>
@endif

<table class="details" role="presentation">
    <tr><td class="lbl">Reference No.</td><td class="val"><strong>{{ $item['reference_no'] }}</strong></td></tr>
    <tr><td class="lbl">Requestor</td><td class="val">{{ $item['requester_name'] }}</td></tr>
    <tr><td class="lbl">Summary</td><td class="val">{{ $item['summary'] }}</td></tr>
    @foreach($item['details'] ?? [] as $d)
        <tr><td class="lbl">{{ $d['label'] }}</td><td class="val">{{ $d['value'] }}</td></tr>
    @endforeach
    <tr><td class="lbl">Status</td><td class="val">{{ $item['status'] }}</td></tr>
</table>
@endsection

@section('actions')
<x-email.button href="{{ $inboxUrl }}">Open Approvals Inbox</x-email.button>
@endsection

@section('fallback-links')
<p>Approvals Inbox: <a href="{{ $inboxUrl }}">{{ $inboxUrl }}</a></p>
@endsection

@section('footer-note')You are receiving this because this request is waiting for you. You will need to sign in to Atlas to open it.@endsection
