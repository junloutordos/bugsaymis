@extends('emails.layouts.base')

@section('header-title','Gate Pass — Approval Needed')
@section('header-subtitle','Gate Pass System')
@section('preheader', 'A gate pass is waiting for your approval. Please act within 24 hours.')

@section('content')
<p class="greeting">Hello <strong>{{ $recipientName ?? 'Approver' }}</strong>,</p>
@if(($stage ?? null) === 'Unit Head')
<p class="lead">A gate pass from a member of your unit is waiting for your check and signature (Unit Head). Please act within <strong>24 hours</strong>. Open the Gate Pass page and sign with your PIN.</p>
@else
<p class="lead">A new gate pass has been submitted and is waiting for your approval. Please act within <strong>24 hours</strong>.</p>
@endif

@include('emails.partials.gatepass_details', ['g' => $g])
@endsection

@section('actions')
<x-email.button href="{{ $approveUrl }}">{{ ($stage ?? null) === 'Unit Head' ? 'Open Gate Pass' : (!empty($reviewFirst) ? 'Review & Approve' : 'Approve Gate Pass') }}</x-email.button>
@if(!empty($declineUrl))<x-email.button href="{{ $declineUrl }}" variant="danger">Decline</x-email.button>@endif
@endsection

@section('fallback-links')
<p>Approve: <a href="{{ $approveUrl }}">{{ $approveUrl }}</a></p>
@if(!empty($declineUrl))<p>Decline: <a href="{{ $declineUrl }}">{{ $declineUrl }}</a></p>@endif
@endsection

@section('footer-note')If you do not have permission to approve this request, you may ignore this email.@endsection
