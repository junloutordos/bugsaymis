@extends('emails.layouts.base')

@section('header-title','Purchase Request — Approval Needed')
@section('header-subtitle','Procurement')
@section('preheader', 'A procurement request is waiting for your approval.')

@section('content')
<p class="greeting">Hello,</p>
<p class="lead">A new purchase request has been submitted and requires your review and approval.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">PR No.</td><td class="val"><strong>{{ $procurement->pr_no ?? '#'.$procurement->id }}</strong></td></tr>
    <tr><td class="lbl">Requested By</td><td class="val">{{ $procurement->requester?->name ?? '—' }}</td></tr>
    <tr><td class="lbl">Purpose</td><td class="val">{{ $procurement->purpose ?? '—' }}</td></tr>
    <tr><td class="lbl">Date Filed</td><td class="val">{{ $procurement->created_at?->format('F j, Y g:i A') ?? '—' }}</td></tr>
</table>
@endsection

@section('actions')
<x-email.button href="{{ $approveUrl }}">Approve</x-email.button>
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('fallback-links')
<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>
@if(!empty($declineUrl))<p>Decline: <a href="{{ $declineUrl }}">{{ $declineUrl }}</a></p>@endif
@endsection

@section('footer-note')If you do not have permission to approve this request, you may ignore this email.@endsection
