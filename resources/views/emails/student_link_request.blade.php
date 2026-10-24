@extends('emails.layouts.base')

@section('header-title','Parent Link Request')
@section('header-subtitle', 'AtlasGo')

@section('content')
<p class="greeting">Hello,</p>
<p class="lead">
    A parent or guardian is requesting to be linked to your AtlasGo account so they can monitor your gate attendance. Please review this request carefully.
</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Requestor</td><td class="val"><strong>{{ $parentName }}</strong></td></tr>
    <tr><td class="lbl">Relationship</td><td class="val">{{ $relationship }}</td></tr>
    <tr><td class="lbl">Expires</td><td class="val">{{ $expiresAt }}</td></tr>
</table>

<p class="lead"><strong>If you approve</strong>, this person will be able to see your gate scan times and receive notifications when you enter or leave campus.</p>

<div style="margin:8px 0 24px;">
    <x-email.button href="{{ $reviewUrl }}">Review Request</x-email.button>
</div>

<div class="callout callout-blue">
    <div class="callout-title">Your Privacy</div>
    If you do not recognize this person or did not expect this request, click <strong>Deny</strong>. The requestor will not be notified of your decision.
</div>

<p style="font-size:13px;color:#94a3b8;margin-top:16px;">This link expires on {{ $expiresAt }}. After expiry, no action is needed.</p>
@endsection
